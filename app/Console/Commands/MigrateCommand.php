<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Database\Backup\BackupFailed;
use App\Database\Backup\DatabaseDumper;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\LastUse;
use App\Database\Backup\PreMigrateBackups;
use App\Database\Backup\UpgradeMarker;
use App\Database\MigrationLock;
use App\Settings\SettingsRegistry;
use Carbon\CarbonImmutable;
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
 *   1. Nothing pending: exit 0, no backup.
 *   2. Otherwise pg_dump (custom format) to TESSERARR_BACKUP_DIR first; a failed
 *      or empty backup stops the run with exit 1 and nothing is migrated.
 *   3. `migrate --force`, then keep the newest backups (the setting backups.keep of
 *      the interface, default 5; TESSERARR_BACKUP_KEEP overrides it).
 *
 * After a run that stopped half-way (UpgradeMarker), the next backup is named
 * `…-mid-upgrade.dump` and the output names the last complete one, with the
 * time it was taken. When Tesserarr was in use since then (LastUse), the new
 * backup counts as a complete one: it holds what the older one does not.
 *
 * The whole sequence holds the MigrationLock (a PostgreSQL advisory lock), so
 * two migrate containers never dump and migrate at the same time, and no
 * restore runs next to it. What an interrupted restore left behind is reported:
 * a closed database is opened again, a missing one is not guessed. Migrations
 * only go forward; going back means restoring the backup (tesserarr:restore)
 * and running the previous image.
 *
 * Logged with origin `cli`: start, the backup's file name and size, the result.
 * Never data from the database.
 */
final class MigrateCommand extends Command
{
    protected $signature = 'tesserarr:migrate
        {--lock-timeout=300 : seconds to wait for another tesserarr:migrate or tesserarr:restore}';

    protected $description = 'Back up the database, then run the pending migrations';

    public function handle(Migrator $migrator, DatabaseDumper $dumper, MigrationLock $lock, DatabaseSwap $swap): int
    {
        $this->log('migrate.start');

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

            return $this->migrate($migrator, $dumper, $keep);
        } finally {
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
            $this->log('migrate.database_check_failed', ['error' => $failure::class], 'warning');
        }

        return true;
    }

    private function migrate(Migrator $migrator, DatabaseDumper $dumper, int $keep): int
    {
        $pending = $this->pending($migrator);
        $directory = (string) config('tesserarr.backup.dir');
        $marker = new UpgradeMarker($directory);
        if ($pending === 0) {
            // Whatever was remembered belongs to an upgrade that is over: it
            // finished, or the previous version runs on this database again.
            $this->finish($marker);
            $this->info('Nothing to migrate; no backup written.');
            $this->log('migrate.nothing_pending');

            return SymfonyCommand::SUCCESS;
        }

        $backups = new PreMigrateBackups($directory);
        $ran = $this->ran($migrator);
        $open = $marker->halfFinishedSince($ran);
        $outdated = null;
        $usedAt = null;
        if ($open !== null) {
            $usedAt = app(LastUse::class)->after($open['at']);
            if ($usedAt !== null || $backups->find($open['backup']) === null) {
                [$outdated, $open] = [$open, null];
            }
        }
        try {
            $startedAt = CarbonImmutable::now('UTC');
            $backup = $backups->write($dumper, (string) config('app.version'), $open !== null);
            if ($open === null) {
                $marker->begin($ran, $backup->name(), $startedAt);
            }
        } catch (BackupFailed $failed) {
            $this->error('Backup failed, nothing was migrated: '.$failed->getMessage());
            $this->log('migrate.backup_failed', ['reason' => $failed->getMessage()], 'error');

            return SymfonyCommand::FAILURE;
        }
        $this->info(sprintf('Backup written: %s (%d bytes)', $backup->name(), $backup->bytes));
        $this->log('migrate.backup_written', ['file' => $backup->name(), 'bytes' => $backup->bytes]);
        if ($open !== null) {
            $backups->pruneMidUpgrade();
            $this->warn(sprintf('An earlier upgrade stopped half-way, so this backup is not the state before it. That state is in %s, taken %s.', $open['backup'], $this->moment($open['at'])));
            $this->log('migrate.half_finished', ['complete_backup' => $open['backup']], 'warning');
        } elseif ($outdated !== null) {
            $this->warnOutdated($outdated, $usedAt, $backup->name());
        }

        // A failing migration is reported by its class only: the message of a
        // QueryException carries SQL and bindings, so it reaches neither the log
        // nor the console, and it is not rethrown to the console kernel either.
        try {
            $code = $this->call('migrate', ['--force' => true]);
        } catch (Throwable $failure) {
            $code = null;
            $error = $failure::class;
        }
        if ($code !== SymfonyCommand::SUCCESS) {
            $error ??= 'exit code '.var_export($code, true);
            $this->error(sprintf('Migration failed (%s); the backup %s is kept.', $error, $backup->name()));
            $this->line(sprintf(
                'To go back to the state before the upgrade: tesserarr:restore %s (taken %s; everything entered after that is lost).',
                $open['backup'] ?? $backup->name(),
                $this->moment($open['at'] ?? $startedAt),
            ));
            $this->log('migrate.failed', ['pending' => $pending, 'error' => $error, 'backup' => $backup->name()], 'error');

            return SymfonyCommand::FAILURE;
        }

        $this->finish($marker);
        $removed = $backups->prune($keep);
        $this->log('migrate.done', ['migrated' => $pending, 'backup' => $backup->name(), 'pruned' => $removed]);
        $this->audit($pending, $backup->name());

        return SymfonyCommand::SUCCESS;
    }

    private function finish(UpgradeMarker $marker): void
    {
        if (! $marker->finish()) {
            $this->log('migrate.marker_left', [], 'warning');
        }
    }

    /**
     * An earlier half-finished upgrade whose backup is no longer the way back:
     * Tesserarr was used since it was taken, or the file is gone.
     *
     * @param  array{backup: string, at: CarbonImmutable}  $older
     */
    private function warnOutdated(array $older, ?CarbonImmutable $usedAt, string $written): void
    {
        if ($usedAt === null) {
            $this->warn(sprintf('An earlier upgrade stopped half-way and its backup %s is gone. The backup written now holds the half migrated state.', $older['backup']));
        } else {
            $this->warn(sprintf('An earlier upgrade stopped half-way and Tesserarr has been in use since (last at %s). The backup written now, %s, holds what was entered since.', $this->moment($usedAt), $written));
            $this->warn(sprintf('The older backup %s was taken %s: restoring it loses everything entered after that.', $older['backup'], $this->moment($older['at'])));
        }
        $this->log('migrate.marker_outdated', ['older_backup' => $older['backup']], 'warning');
    }

    private function moment(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s \\U\\T\\C');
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
    private function audit(int $migrated, string $backup): void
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
