<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Database\Backup\BackupFailed;
use App\Database\Backup\BackupFile;
use App\Database\Backup\CompleteState;
use App\Database\Backup\DatabaseDumper;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\PreMigrateBackups;
use App\Database\DatabaseFailure;
use App\Database\DatabaseUnavailable;
use App\Database\DatabaseWait;
use App\Database\MigrationLock;
use App\Database\MigrationLockGuard;
use App\Database\MigrationLockLost;
use App\Runtime\RequiredMailer;
use App\Runtime\RequiredQueue;
use App\Runtime\RequiredSession;
use App\Settings\SettingsRegistry;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Throwable;

/**
 * The migration step of an upgrade, run by the one-off compose service
 * `migrate` before web, worker, scheduler and reverb start.
 *
 *   1. Nothing pending: record the state as complete, exit 0, no backup.
 *   2. Otherwise pg_dump (custom format) to TESSERARR_BACKUP_DIR first; a failed
 *      or empty backup stops the run with exit 1 and nothing is migrated. An
 *      empty database needs none.
 *   3. `migrate --force`, record the state as complete, then keep the newest
 *      backups (the setting backups.keep of the interface, default 5;
 *      TESSERARR_BACKUP_KEEP overrides it).
 *
 * The recorded state (CompleteState) is a row in the database itself: when the
 * migrations that have run differ from it, an upgrade stopped half-way and the
 * backup is named `…-mid-upgrade.dump`. A database without the row is taken as
 * complete, and the row is written before anything changes.
 *
 * Before anything it waits for the database server (DatabaseWait). When the
 * connection or the lock is lost before the first migration has begun, it starts
 * over, three attempts in all; once one has begun nothing is tried again, and no
 * further migration starts without the lock.
 *
 * The whole sequence holds the MigrationLock (a PostgreSQL advisory lock), so
 * two migrate containers never dump and migrate at the same time, and no
 * restore runs next to it. What an interrupted restore left behind is reported:
 * a closed database is opened again, a missing one is not guessed. Migrations
 * only go forward; going back means restoring a backup (tesserarr:restore)
 * and running the previous image.
 *
 * Logged with origin `cli`: start, the backup's file name and size, the result.
 * Never data from the database.
 */
final class MigrateCommand extends Command
{
    /** How often the run starts over when the connection is lost before the first migration. */
    private const ATTEMPTS = 3;

    protected $signature = 'tesserarr:migrate
        {--lock-timeout=300 : seconds to wait for another tesserarr:migrate or tesserarr:restore}
        {--database-timeout=60 : seconds to wait for the database server to answer}';

    protected $description = 'Back up the database, then run the pending migrations';

    /** True once a migration has begun: nothing is tried a second time then. */
    private bool $migrating = false;

    /**
     * The newest backup this run wrote, with what the database looked like then.
     *
     * @var array{file: BackupFile, ran: list<string>, half: bool}|null
     */
    private ?array $written = null;

    public function handle(Migrator $migrator, DatabaseDumper $dumper, DatabaseSwap $swap, DatabaseWait $wait, MigrationLockGuard $guard): int
    {
        $config = $this->laravel->make('config');
        $problem = $this->laravel->environment('testing') ? null
            : RequiredQueue::problem($config) ?? RequiredMailer::problem($config, $this->laravel->environment())
                ?? RequiredSession::problem($config, $this->laravel->environment());
        if ($problem !== null) {
            $this->error($problem);

            return StartCommand::BAD_CONFIGURATION;
        }
        $this->log('migrate.start');
        $this->written = null;

        for ($attempt = 1; ; $attempt++) {
            $this->migrating = false;
            try {
                $wait->until((int) $this->option('database-timeout'), function (string $state): void {
                    $this->line(sprintf('Waiting for the database: %s.', $state));
                    $this->log('migrate.database_waiting', ['state' => $state]);
                });

                return $this->attempt($migrator, $dumper, app(MigrationLock::class), $swap, $guard);
            } catch (DatabaseUnavailable $unavailable) {
                return $this->unavailable($unavailable->getMessage());
            } catch (Throwable $failure) {
                if ($this->migrating || ! DatabaseFailure::isDatabase($failure)) {
                    throw $failure;
                }
                if (DatabaseFailure::transient($failure) === null) {
                    return $this->unavailable('The database cannot be used: '.DatabaseFailure::reason($failure));
                }
                if ($attempt >= self::ATTEMPTS) {
                    return $this->unavailable(sprintf('The connection to the database was lost %d times', self::ATTEMPTS));
                }
                $this->warn('The connection to the database was lost before anything was migrated; starting over.');
                $this->log('migrate.connection_lost', ['attempt' => $attempt], 'warning');
                $swap->reconnect();
            }
        }
    }

    private function unavailable(string $reason): int
    {
        $this->error($reason.'; nothing was migrated.');
        $this->log('migrate.database_unavailable', ['reason' => $reason], 'error');

        return SymfonyCommand::FAILURE;
    }

    /** Everything under the lock. Up to the first migration it may be run again. */
    private function attempt(Migrator $migrator, DatabaseDumper $dumper, MigrationLock $lock, DatabaseSwap $swap, MigrationLockGuard $guard): int
    {
        if (! $lock->acquire((int) $this->option('lock-timeout'))) {
            $this->error('Another tesserarr:migrate or tesserarr:restore is running; nothing was migrated.');
            $this->log('migrate.locked', [], 'error');

            return SymfonyCommand::FAILURE;
        }

        try {
            if (! $this->databaseReady($swap)) {
                return SymfonyCommand::FAILURE;
            }
            try {
                $keep = app(SettingsRegistry::class)->backupKeep();
            } catch (InvalidArgumentException $invalid) {
                $this->error($invalid->getMessage().'; nothing was migrated.');
                $this->log('migrate.invalid_config', ['setting' => 'backups.keep'], 'error');

                return SymfonyCommand::FAILURE;
            }

            return $this->migrate($migrator, $dumper, $keep, $lock, $guard);
        } finally {
            $guard->watch(null);
            // A failed release must not replace the result or the original
            // failure; the session lock falls when the connection ends anyway.
            try {
                $lock->release();
            } catch (Throwable $unlock) {
                $this->log('migrate.unlock_failed', ['error' => $unlock::class], 'warning');
            }
        }
    }

    /**
     * What a restore that was stopped half-way left behind. Only a closed
     * database is repaired here: the lock says that no restore is running. When
     * the server cannot be asked, the migration goes on and fails by itself.
     */
    private function databaseReady(DatabaseSwap $swap): bool
    {
        try {
            $missing = $swap->missingDatabaseHint();
            if ($missing !== null) {
                foreach ($missing as $line) {
                    $this->error($line);
                }
                $this->log('migrate.database_missing', [], 'error');

                return false;
            }
            if (! $swap->isOpen()) {
                $swap->open();
                $this->warn('An interrupted restore left the database closed for connections; it is open again, with the data from before that restore.');
                $this->log('migrate.database_opened', [], 'warning');
            }
            $leftovers = $swap->leftovers();
            if ($leftovers !== []) {
                $this->warn(sprintf('Left over from an interrupted restore: %s. Remove with: artisan tesserarr:restore --remove-leftovers', implode(', ', $leftovers)));
                $this->log('migrate.restore_leftovers', ['databases' => $leftovers], 'warning');
            }
        } catch (Throwable $failure) {
            if (DatabaseFailure::transient($failure) !== null) {
                throw $failure;
            }
            $this->log('migrate.database_check_failed', ['error' => $failure::class], 'warning');
        }

        return true;
    }

    private function migrate(Migrator $migrator, DatabaseDumper $dumper, int $keep, MigrationLock $lock, MigrationLockGuard $guard): int
    {
        $state = new CompleteState;
        $pending = $this->pending($migrator);
        $ran = $this->ran($migrator);
        if ($pending === 0) {
            // All migrations of this version have run, also of the previous
            // version after a failed upgrade: this is a state to go back to.
            if (! $this->record($state, fn () => $ran)) {
                return SymfonyCommand::FAILURE;
            }
            $this->info('Nothing to migrate; no backup written.');
            $this->log('migrate.nothing_pending');

            return SymfonyCommand::SUCCESS;
        }

        $backups = new PreMigrateBackups((string) config('tesserarr.backup.dir'));
        $recorded = $state->recorded();
        if ($recorded === null) {
            // Written before the dump and the first migration, so that a run
            // that fails from here on is seen as half finished.
            if (! $this->record($state, fn () => $ran)) {
                return SymfonyCommand::FAILURE;
            }
            if ($ran !== []) {
                $this->line('No complete state was recorded yet: the database is taken as complete.');
            }
        }
        $half = $recorded !== null && ! CompleteState::matches($recorded, $ran);

        $backup = null;
        if ($ran === [] && ! $state->holdsData()) {
            $this->info('The database is empty; no backup needed.');
        } else {
            try {
                // Only a dump taken wholly under the lock counts.
                $backup = $backups->write($dumper, (string) config('app.version'), $half, $lock->held(...));
            } catch (BackupFailed $failed) {
                // A server that restarts takes the dump and the lock with it.
                if (! $lock->held()) {
                    throw new MigrationLockLost;
                }
                $this->error('Backup failed, nothing was migrated: '.$failed->getMessage());
                $this->log('migrate.backup_failed', ['reason' => $failed->getMessage()], 'error');

                return SymfonyCommand::FAILURE;
            }
            $this->info(sprintf('Backup written: %s (%d bytes)', $backup->name(), $backup->bytes));
            $this->log('migrate.backup_written', ['file' => $backup->name(), 'bytes' => $backup->bytes]);
            $this->replaceEarlierBackup($backups, $backup, $ran, $half);
            if ($half) {
                $backups->pruneMidUpgrade();
                $this->warn('An earlier upgrade stopped half-way, so this backup is not a complete state.');
                $this->log('migrate.half_finished', [], 'warning');
            }
        }

        // A failing migration is reported by its class only: the message of a
        // QueryException carries SQL and bindings, so it reaches neither the log
        // nor the console, and it is not rethrown to the console kernel either.
        if (! $lock->held()) {
            throw new MigrationLockLost;
        }
        $guard->watch($lock);
        $thrown = null;
        $code = null;
        try {
            $code = $this->call('migrate', ['--force' => true]);
        } catch (Throwable $failure) {
            $thrown = $failure;
        }
        $this->migrating = $guard->started() || $code === SymfonyCommand::SUCCESS;
        // No migration has begun: a lost lock or connection means starting over,
        // not a failed migration.
        if (! $this->migrating) {
            if ($thrown instanceof MigrationLockLost || ($code !== SymfonyCommand::SUCCESS && ! $lock->held())) {
                throw new MigrationLockLost;
            }
            if ($thrown !== null && DatabaseFailure::transient($thrown) !== null) {
                throw $thrown;
            }
        }
        if ($code !== SymfonyCommand::SUCCESS) {
            if ($thrown instanceof MigrationLockLost) {
                $this->error($thrown->getMessage().' So no further migration was run.');
            }
            $error = $thrown === null ? 'exit code '.var_export($code, true) : $thrown::class;
            $this->reportFailedMigration($error, $backups, $backup);
            $this->log('migrate.failed', ['pending' => $pending, 'error' => $error, 'backup' => $backup?->name()], 'error');

            return SymfonyCommand::FAILURE;
        }

        $removed = $backups->prune($keep);
        $this->log('migrate.done', ['migrated' => $pending, 'backup' => $backup?->name(), 'pruned' => $removed]);
        $this->audit($pending, $backup?->name());

        // Recorded last: when only this fails, the next run finds nothing pending
        // and records the state, and the audit entry has been written once already.
        if (! $this->record($state, fn () => $this->ran($migrator))) {
            return SymfonyCommand::FAILURE;
        }

        return SymfonyCommand::SUCCESS;
    }

    /**
     * An attempt that started over dumps again: the lock was gone in between, so
     * the earlier dump may be stale. Only after the new one is complete (taken
     * under the lock and renamed), the earlier one of this run goes, so repeated attempts do not push older
     * backups out of the kept set. It stays when the database has moved on
     * since (other migrations have run): it is then another state to go back to.
     *
     * @param  list<string>  $ran
     */
    private function replaceEarlierBackup(PreMigrateBackups $backups, BackupFile $new, array $ran, bool $half): void
    {
        $earlier = $this->written;
        if ($earlier !== null && $earlier['half'] === $half && CompleteState::matches($earlier['ran'], $ran)
            && $backups->deleteOwnFile($earlier['file']->name())) {
            $this->log('migrate.backup_replaced', ['file' => $earlier['file']->name(), 'by' => $new->name()]);
        }
        $this->written = ['file' => $new, 'ran' => $ran, 'half' => $half];
    }

    /**
     * Says what there is to go back to; which of it is right depends on what
     * happened since, which the command does not guess.
     */
    private function reportFailedMigration(string $error, PreMigrateBackups $backups, ?BackupFile $written): void
    {
        $this->error($written === null
            ? sprintf('Migration failed (%s).', $error)
            : sprintf('Migration failed (%s); the backup %s is kept.', $error, $written->name()));
        $offered = $backups->offered();
        if ($offered === []) {
            $this->line('There is no backup in the backup folder.');

            return;
        }
        $this->line('Backups, complete ones first:');
        foreach ($offered as $backup) {
            $this->line(sprintf('  %s  taken %s  %s', $backup['name'], $backup['taken'], $backup['state']));
        }
        // Complete ones come first: a half finished one at the top means there is no other.
        if (PreMigrateBackups::isMidUpgrade($offered[0]['name'])) {
            $this->line('There is no complete backup: restoring one of these brings the half finished upgrade back, it does not undo it. Upgrade to a fixed release, or go back with a dump of your own from before the upgrade.');

            return;
        }
        $this->line('To go back: tesserarr:restore <name>. Everything entered after the time that backup was taken is missing then.');
    }

    /** @param  Closure(): list<string>  $ran  asked inside, so that its failure is handled too */
    private function record(CompleteState $state, Closure $ran): bool
    {
        try {
            $state->record($ran());
        } catch (Throwable $failure) {
            // Before the first migration the run starts over instead.
            if (! $this->migrating && DatabaseFailure::transient($failure) !== null) {
                throw $failure;
            }
            $this->error(sprintf('The state of the database could not be recorded (%s); run the command again.', $failure::class));
            $this->log('migrate.state_not_recorded', ['error' => $failure::class], 'error');

            return false;
        }

        return true;
    }

    private function pending(Migrator $migrator): int
    {
        $paths = array_merge($migrator->paths(), [$this->laravel->databasePath('migrations')]);
        $files = $migrator->getMigrationFiles($paths);

        return count(array_diff(array_keys($files), $this->ran($migrator)));
    }

    /** @return list<string> */
    private function ran(Migrator $migrator): array
    {
        return $migrator->repositoryExists() ? array_values($migrator->getRepository()->getRan()) : [];
    }

    /**
     * The audit entry of the console, written once the migrations have run (the audit table may be one of
     * them, so nothing is written before). A failure to write it does not undo the migration: it is logged.
     */
    private function audit(int $migrated, ?string $backup): void
    {
        try {
            app(AuditLogger::class)->record(AuditAction::DatabaseMigrated, Actor::console(), null, ['migrated' => $migrated, 'backup' => $backup]);
        } catch (Throwable $failure) {
            $this->log('migrate.audit_failed', ['error' => $failure::class], 'warning');
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function log(string $event, array $context = [], string $level = 'info'): void
    {
        Log::log($level, $event, ['origin' => 'cli', 'command' => 'tesserarr:migrate'] + $context);
    }
}
