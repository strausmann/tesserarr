<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Support\TerminalText;
use App\Database\Backup\DatabaseRestorer;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\PreMigrateBackups;
use App\Database\Backup\RestoreFailed;
use App\Database\DatabaseFailure;
use App\Database\DatabaseUnavailable;
use App\Database\DatabaseWait;
use App\Database\MigrationLock;
use App\Database\Restore\CurrentState;
use App\Database\Restore\RestoreOutcome;
use App\Database\Restore\RestoreReconciliation;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Puts a backup of TESSERARR_BACKUP_DIR back.
 *
 *   1. The file must be a backup in that folder that pg_restore can list.
 *   2. No tesserarr:migrate or second restore runs (MigrationLock).
 *   3. Nobody else may be connected to the database; it is then closed for new
 *      connections until the end of the run.
 *   4. The backup goes into a new database.
 *   5. Only when that worked, the database in use is renamed to
 *      `<name>_before_<time>` and the new one takes its name, both in one
 *      transaction.
 *
 * Between 4 and 5 the new database is reconciled (ADR-0034): everything that
 * lets somebody in is ended, and what was revoked, locked or removed since the
 * backup is taken over from the database in use, which is only read.
 * --dry-run stops there and drops the new database again;
 * --after-manual-restore ends access in the database in use after a restore
 * with pg_restore.
 *
 * Nothing is dropped that existed before the run. A run that was killed leaves
 * `<name>_restore_<time>` behind and the database closed: the next run and
 * tesserarr:migrate report it and open the database again, and
 * --remove-leftovers drops those copies. Without a file name it lists the
 * backups.
 */
final class RestoreCommand extends Command
{
    /** How often the server is asked after a failure, a second apart. */
    private const SERVER_ATTEMPTS = 30;

    protected $signature = 'tesserarr:restore
        {file? : name of a backup in the backup folder; without it the backups are listed}
        {--remove-leftovers : drop the databases an interrupted restore left behind}
        {--dry-run : show what a restore of the file would end and take over, without changing anything}
        {--without-comparison : restore although the current database cannot be compared (empty, unreadable or of another installation)}
        {--after-manual-restore : after a restore with pg_restore, end sessions, open invitations and links in the database}
        {--database-timeout=60 : seconds to wait for the database server to answer}';

    protected $description = 'Restore a backup into the database; the current database is kept under another name';

    public function handle(
        DatabaseRestorer $restorer,
        DatabaseSwap $swap,
        MigrationLock $lock,
        DatabaseWait $wait,
        RestoreReconciliation $reconciliation,
    ): int {
        $backups = new PreMigrateBackups((string) config('tesserarr.backup.dir'));
        $file = $this->argument('file');
        if ($this->option('without-comparison') && (! is_string($file) || $this->option('dry-run') || $this->option('remove-leftovers'))) {
            return $this->refuse('--without-comparison goes with the restore of a file.');
        }
        if ($this->option('after-manual-restore')) {
            if (is_string($file) || $this->option('remove-leftovers') || $this->option('dry-run')) {
                return $this->refuse('--after-manual-restore takes no file name and no other option.');
            }

            return $this->locked($wait, $lock, fn (): int => $this->endAccess($swap, $reconciliation));
        }
        if ($this->option('dry-run') && (! is_string($file) || $this->option('remove-leftovers'))) {
            return $this->refuse('--dry-run takes the file name of a backup.');
        }
        if ($this->option('remove-leftovers')) {
            if (is_string($file)) {
                return $this->refuse('--remove-leftovers takes no file name.');
            }

            return $this->locked($wait, $lock, fn (): int => $this->removeLeftovers($swap));
        }
        if (! is_string($file)) {
            $this->table(['Backup', 'Taken', 'State'], $backups->offered());
            $this->openIfClosed($swap, $lock);
            $this->reportLeftovers($swap);

            return SymfonyCommand::SUCCESS;
        }

        $path = $backups->find($file);
        if ($path === null) {
            return $this->refuse('There is no backup of that name in the backup folder; run tesserarr:restore without a name to list them.');
        }
        try {
            $restorer->verify($path);
        } catch (Throwable $failure) {
            return $this->refuse($failure->getMessage().'.', $failure instanceof RestoreFailed ? $failure->lines : []);
        }

        return $this->locked($wait, $lock, fn (): int => $this->option('dry-run')
            ? $this->preview($restorer, $swap, $reconciliation, $path)
            : $this->restore($restorer, $swap, $lock, $reconciliation, $path));
    }

    /**
     * @param  callable(): int  $run
     */
    private function locked(DatabaseWait $wait, MigrationLock $lock, callable $run): int
    {
        try {
            $wait->until((int) $this->option('database-timeout'), function (string $state): void {
                $this->line(sprintf('Waiting for the database: %s.', $state));
            });
            if (! $lock->acquire(1)) {
                return $this->refuse('A tesserarr:migrate or another tesserarr:restore is running.');
            }
        } catch (DatabaseUnavailable $unavailable) {
            return $this->refuse($unavailable->getMessage().'.');
        } catch (Throwable $failure) {
            return $this->refuse(sprintf('The database server cannot be asked (%s).', $failure::class));
        }
        try {
            return $run();
        } finally {
            // After a failed restore the session of this lock is already closed
            // (report()), and the lock fell with it: nothing to release.
            try {
                if ($lock->held()) {
                    $lock->release();
                }
            } catch (Throwable $unlock) {
                $this->log('restore.unlock_failed', ['error' => $unlock::class], 'warning');
            }
        }
    }

    /**
     * The same load and reconciliation as a restore, then the copy is dropped.
     * The database in use stays open: it is only read.
     */
    private function preview(DatabaseRestorer $restorer, DatabaseSwap $swap, RestoreReconciliation $reconciliation, string $path): int
    {
        $name = basename($path);
        $new = $swap->restoreName(Carbon::now('UTC')->format('YmdHis'));
        $created = false;
        try {
            if (! $swap->exists($swap->database())) {
                return $this->refuse('The database is missing.');
            }
            $this->info(sprintf('Preview of %s: loading it into a temporary database …', $name));
            $current = CurrentState::capture($swap->openReader());
            $swap->closeReader();
            $swap->create($new);
            $created = true;
            $restorer->restore($path, $new);
            $this->show($reconciliation->run($swap->configurationFor($new), $current, $name, false), preview: true);
            $this->line('Nothing was changed.');

            return SymfonyCommand::SUCCESS;
        } catch (Throwable $failure) {
            $this->errorLines($failure instanceof RestoreFailed ? $failure->lines : []);
            $this->error(sprintf('Preview failed: %s. Nothing was changed.', $failure instanceof RestoreFailed ? $failure->getMessage() : $failure::class));
            $this->log('restore.preview_failed', ['backup' => $name, 'error' => $failure::class], 'error');

            return SymfonyCommand::FAILURE;
        } finally {
            $swap->closeReader();
            if ($created) {
                $this->discard($swap, $new);
            }
        }
    }

    /** After a restore with pg_restore: there is no second database to compare with. */
    private function endAccess(DatabaseSwap $swap, RestoreReconciliation $reconciliation): int
    {
        try {
            if (! $swap->isOpen()) {
                $swap->open();
            }
            $outcome = $reconciliation->run($swap->configurationFor($swap->database()), null, null, false);
        } catch (Throwable $failure) {
            return $this->refuse($this->describe($failure));
        }
        $this->show($outcome);
        $this->log('restore.access_ended', $outcome->ended->toContext());

        return SymfonyCommand::SUCCESS;
    }

    private function show(RestoreOutcome $outcome, bool $preview = false): void
    {
        foreach ($outcome->lines($preview) as [$kind, $text]) {
            $kind === 'warn' ? $this->warn($text) : $this->line($text);
        }
    }

    private function restore(
        DatabaseRestorer $restorer,
        DatabaseSwap $swap,
        MigrationLock $lock,
        RestoreReconciliation $reconciliation,
        string $path,
    ): int {
        try {
            $missing = $swap->missingDatabaseHint();
            if ($missing !== null) {
                foreach ($missing as $line) {
                    $this->line($line);
                }

                return $this->refuse('The database is missing.');
            }
            if (! $swap->isOpen()) {
                $swap->open();
                $this->warn('An interrupted restore left the database closed for connections; it is open again.');
            }
            $this->reportLeftovers($swap);
            if ($swap->database() === config('database.connections.'.config('database.default').'.database')) {
                DB::purge();
            }
            if ($swap->connections() > 0) {
                return $this->refuse('The database is in use. Stop web, worker, scheduler and reverb first.');
            }
        } catch (Throwable $failure) {
            return $this->refuse($this->describe($failure));
        }

        $name = basename($path);
        $stamp = Carbon::now('UTC')->format('YmdHis');
        $new = $swap->restoreName($stamp);
        $old = $swap->keptName($stamp);
        try {
            // A second restore within the same second would meet the name of the first.
            if ($swap->exists($old)) {
                return $this->refuse(sprintf('A database called %s exists already; run the command again.', $old));
            }
        } catch (Throwable $failure) {
            return $this->refuse($this->describe($failure));
        }
        $this->info(sprintf('Restoring %s into a new database …', $name));
        $created = false;
        $swapping = false;
        try {
            $swap->create($new);
            $created = true;
            // Opened before the database is closed, read while nobody can change it.
            $reader = $swap->openReader();
            // Closed first and counted after: no session can start in between.
            $swap->close();
            $this->refuseSessions($swap);
            // Read in full before the load, which can take longer than the server keeps a session.
            $current = CurrentState::capture($reader);
            $swap->closeReader();
            $restorer->restore($path, $new);
            $outcome = $reconciliation->run($swap->configurationFor($new), $current, $name, ! $this->option('without-comparison'));
            $this->refuseSessions($swap);
            $swapping = true;
            $swap->swap($new, $old);
        } catch (Throwable $failure) {
            $swap->closeReader();
            $swapped = $this->report($failure, $swap, $lock, $old, $new, $swapping);
            if ($created && ! $swapped) {
                $this->discard($swap, $new);
            }
            $this->log('restore.failed', ['backup' => $name, 'error' => $failure::class], 'error');

            return SymfonyCommand::FAILURE;
        }

        $this->info(sprintf('Restored %s. The database as it was is kept as %s.', $name, $old));
        $this->line(sprintf('Once everything is fine you can remove it: docker compose exec postgres dropdb -U %s %s', config('database.connections.pgsql.username'), $old));
        $this->show($outcome);
        $this->log('restore.done', ['backup' => $name, 'kept' => $old]);

        return SymfonyCommand::SUCCESS;
    }

    /**
     * Opens a database that an interrupted restore left closed. Only with the
     * lock: while a restore runs, the database is closed on purpose.
     */
    private function openIfClosed(DatabaseSwap $swap, MigrationLock $lock): void
    {
        try {
            if ($swap->isOpen() || ! $lock->acquire(1)) {
                return;
            }
            try {
                $swap->open();
                $this->warn('An interrupted restore left the database closed for connections; it is open again.');
                $this->log('restore.database_opened', [], 'warning');
            } finally {
                $lock->release();
            }
        } catch (Throwable $failure) {
            $this->log('restore.database_check_failed', ['error' => $failure::class], 'warning');
        }
    }

    /** @throws RestoreFailed when a session uses the database */
    private function refuseSessions(DatabaseSwap $swap): void
    {
        if ($swap->connections() > 0) {
            throw new RestoreFailed('the database is in use, stop web, worker, scheduler and reverb first');
        }
    }

    private function reportLeftovers(DatabaseSwap $swap): void
    {
        try {
            $leftovers = $swap->leftovers();
        } catch (Throwable) {
            return;
        }
        if ($leftovers !== []) {
            $this->warn(sprintf('Left over from an interrupted restore: %s.', implode(', ', $leftovers)));
            $this->line('They take disk space and nothing reads them. Remove them with: tesserarr:restore --remove-leftovers');
        }
    }

    private function removeLeftovers(DatabaseSwap $swap): int
    {
        try {
            $leftovers = $swap->leftovers();
        } catch (Throwable $failure) {
            return $this->refuse(sprintf('The database server cannot be asked (%s).', $failure::class));
        }
        $failed = false;
        foreach ($leftovers as $database) {
            try {
                $swap->drop($database);
                $this->info(sprintf('Removed %s.', $database));
                $this->log('restore.leftover_removed', ['database' => $database]);
            } catch (Throwable $failure) {
                $failed = true;
                $this->error(sprintf('Could not remove %s (%s).', $database, $failure::class));
                $this->log('restore.discard_failed', ['database' => $database, 'error' => $failure::class], 'warning');
            }
        }
        if ($leftovers === []) {
            $this->info('Nothing is left over.');
        }

        return $failed ? SymfonyCommand::FAILURE : SymfonyCommand::SUCCESS;
    }

    /** A failure of the database in fixed words: its own message names the host and the user. */
    private function describe(Throwable $failure): string
    {
        return DatabaseFailure::isDatabase($failure)
            ? 'The database cannot be used: '.DatabaseFailure::reason($failure).'.'
            : $failure->getMessage().'.';
    }

    /**
     * @param  list<string>  $lines
     */
    private function refuse(string $reason, array $lines = []): int
    {
        $this->errorLines($lines);
        $this->error($reason.' Nothing was changed.');
        $this->log('restore.refused', [], 'error');

        return SymfonyCommand::FAILURE;
    }

    /**
     * A failed restore: what pg_restore said, the state of the databases and the
     * next step. The lines go to the console only, never into the log. The
     * connection to the server may be what failed, so the server is asked over
     * a new one, for a while, before anything is said about the databases.
     * The swap took place when, after it was tried, this run's copy is gone and
     * the kept database is there: the copy alone may also have been removed as
     * a leftover once the lock was gone, and the kept name was free before the
     * run. The lock may have gone with the server's session, so the database is
     * opened under a new one.
     *
     * @return bool false only when the server says that nothing was swapped
     */
    private function report(Throwable $failure, DatabaseSwap $swap, MigrationLock $lock, string $kept, string $new, bool $swapping): bool
    {
        $this->errorLines($failure instanceof RestoreFailed ? $failure->lines : []);
        $this->error(sprintf('Restore failed: %s.', $failure instanceof RestoreFailed ? $failure->getMessage() : $failure::class));
        try {
            $lock->release();
        } catch (Throwable $unlock) {
            $this->log('restore.unlock_failed', ['error' => $unlock::class], 'warning');
        }
        $swapped = null;
        $taken = false;
        for ($attempt = 1; $swapped === null && $attempt <= self::SERVER_ATTEMPTS; $attempt++) {
            try {
                $swap->reconnect();
                if ($swapping && ! $swap->exists($new) && $swap->exists($kept)) {
                    $swapped = true;
                } else {
                    $taken = ! $this->openUnderNewLock($swap);
                    $swapped = false;
                }
            } catch (Throwable $unreachable) {
                if ($attempt === self::SERVER_ATTEMPTS) {
                    $this->log('restore.state_unknown', ['error' => $unreachable::class], 'error');
                } else {
                    Sleep::for(1)->second();
                }
            }
        }
        if ($swapped === true) {
            $this->line(sprintf('The databases were swapped all the same: the restored one is in use, the one from before is %s.', $kept));

            return true;
        }
        if ($swapped === null) {
            $this->line(sprintf('The database server does not answer. The database %s may be closed for new connections, and the half loaded copy %s may be left.', $swap->database(), $new));
            $this->line('Once the server answers, this opens it (so do `docker compose up -d --wait` and tesserarr:restore without a name):');
            $this->line(sprintf(
                'docker compose exec postgres psql -U %s -d postgres -c \'alter database "%s" allow_connections true\'',
                config('database.connections.pgsql.username'),
                $swap->database(),
            ));

            return true;
        }
        if ($taken) {
            $this->line('The database in use is unchanged. Another tesserarr:migrate or tesserarr:restore has started meanwhile and looks after it now.');

            return false;
        }
        $this->line('The database in use is unchanged and open.');
        $this->line('Next: fix the cause and run tesserarr:restore again, with this backup or another one (without a name it lists them). `docker compose logs postgres` has the full messages.');

        return false;
    }

    /** Opens the database unless another run holds the lock by now. */
    private function openUnderNewLock(DatabaseSwap $swap): bool
    {
        $lock = app(MigrationLock::class);
        if (! $lock->acquire(1)) {
            return false;
        }
        try {
            $swap->open();
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * @param  list<string>  $lines
     */
    private function errorLines(array $lines): void
    {
        foreach ($lines as $line) {
            // What pg_restore prints can quote the content of the backup: no control characters reach the terminal.
            $this->line('  '.OutputFormatter::escape(TerminalText::safe($line)));
        }
    }

    private function discard(DatabaseSwap $swap, string $database): void
    {
        try {
            $swap->drop($database);
        } catch (Throwable $failure) {
            $this->log('restore.discard_failed', ['database' => $database, 'error' => $failure::class], 'warning');
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function log(string $event, array $context = [], string $level = 'info'): void
    {
        Log::log($level, $event, ['origin' => 'cli', 'command' => 'tesserarr:restore'] + $context);
    }
}
