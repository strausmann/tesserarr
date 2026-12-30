<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Database\Backup\DatabaseRestorer;
use App\Database\Backup\DatabaseSwap;
use App\Database\Backup\PreMigrateBackups;
use App\Database\Backup\RestoreFailed;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Puts a backup of TESSERARR_BACKUP_DIR back.
 *
 *   1. The file must be a backup in that folder that pg_restore can list.
 *   2. Nobody else may be connected to the database.
 *   3. The backup goes into a new database.
 *   4. Only when that worked, the database in use is renamed to
 *      `<name>_before_<time>` and the new one takes its name.
 *
 * Nothing is dropped that existed before the run. Without a file name it lists
 * the backups.
 */
final class RestoreCommand extends Command
{
    protected $signature = 'tesserarr:restore
        {file? : name of a backup in the backup folder; without it the backups are listed}';

    protected $description = 'Restore a backup into the database; the current database is kept under another name';

    public function handle(DatabaseRestorer $restorer, DatabaseSwap $swap): int
    {
        $backups = new PreMigrateBackups((string) config('tesserarr.backup.dir'));
        $file = $this->argument('file');
        if (! is_string($file)) {
            $this->table(['Backup', 'State'], array_map(static fn (string $name): array => [
                $name,
                PreMigrateBackups::isMidUpgrade($name) ? 'half-finished upgrade' : 'complete, from before an upgrade',
            ], array_reverse($backups->names())));

            return SymfonyCommand::SUCCESS;
        }

        $path = $backups->find($file);
        if ($path === null) {
            return $this->refuse('There is no backup of that name in the backup folder; run tesserarr:restore without a name to list them.');
        }
        try {
            $restorer->verify($path);
            $ownDatabase = $swap->database() === config('database.connections.'.config('database.default').'.database');
            if ($ownDatabase) {
                DB::purge();
            }
            if ($swap->connections() > 0) {
                return $this->refuse('The database is in use. Stop web, worker, scheduler and reverb first.');
            }
        } catch (Throwable $failure) {
            return $this->refuse($failure->getMessage().'.', $failure instanceof RestoreFailed ? $failure->lines : []);
        }

        $name = basename($path);
        $stamp = Carbon::now('UTC')->format('YmdHis');
        $new = substr($swap->database(), 0, 40).'_restore_'.$stamp;
        $old = substr($swap->database(), 0, 40).'_before_'.$stamp;
        $this->info(sprintf('Restoring %s into a new database …', $name));
        $created = false;
        // True while no database carries the name the application expects.
        $stranded = false;
        try {
            $swap->create($new);
            $created = true;
            $restorer->restore($path, $new);
            $swap->rename($swap->database(), $old);
            $stranded = true;
            try {
                $swap->rename($new, $swap->database());
            } catch (Throwable $failure) {
                $swap->rename($old, $swap->database());
                $stranded = false;
                throw $failure;
            }
        } catch (Throwable $failure) {
            if ($created && ! $stranded) {
                $this->discard($swap, $new);
            }
            $this->report($failure, $swap->database(), $stranded ? $old : null, $new);
            $this->log('restore.failed', ['backup' => $name, 'error' => $failure::class], 'error');

            return SymfonyCommand::FAILURE;
        }

        $this->info(sprintf('Restored %s. The database as it was is kept as %s.', $name, $old));
        $this->line(sprintf('Once everything is fine you can remove it: docker compose exec postgres dropdb -U %s %s', config('database.connections.pgsql.username'), $old));
        $this->log('restore.done', ['backup' => $name, 'kept' => $old]);
        try {
            app(AuditLogger::class)->record(AuditAction::DatabaseRestored, Actor::console(), null, ['backup' => $name]);
        } catch (Throwable $failure) {
            $this->log('restore.audit_failed', ['error' => $failure::class], 'warning');
        }

        return SymfonyCommand::SUCCESS;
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
     * next step. The lines go to the console only, never into the log.
     *
     * @param  string|null  $stranded  the name of the database as it was, when it could not be renamed back
     */
    private function report(Throwable $failure, string $database, ?string $stranded, string $restored): void
    {
        $this->errorLines($failure instanceof RestoreFailed ? $failure->lines : []);
        $this->error(sprintf('Restore failed: %s.', $failure->getMessage()));
        if ($stranded === null) {
            $this->line('The database in use is unchanged.');
            $this->line('Next: fix the cause and run tesserarr:restore again, with this backup or another one (without a name it lists them). `docker compose logs postgres` has the full messages.');

            return;
        }
        $user = (string) config('database.connections.pgsql.username');
        $this->line(sprintf('No database is called %s now. The database as it was is called %s, the restored one %s.', $database, $stranded, $restored));
        $this->line('Rename it back before you start the application:');
        $this->line(sprintf('docker compose exec postgres psql -U %s -d postgres -c \'alter database "%s" rename to "%s"\'', $user, $stranded, $database));
    }

    /**
     * @param  list<string>  $lines
     */
    private function errorLines(array $lines): void
    {
        foreach ($lines as $line) {
            $this->line('  '.OutputFormatter::escape($line));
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
