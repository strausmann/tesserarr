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
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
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
            return $this->refuse($failure->getMessage().'.');
        }

        $name = basename($path);
        $stamp = Carbon::now('UTC')->format('YmdHis');
        $new = substr($swap->database(), 0, 40).'_restore_'.$stamp;
        $old = substr($swap->database(), 0, 40).'_before_'.$stamp;
        $this->info(sprintf('Restoring %s into a new database …', $name));
        $created = false;
        try {
            $swap->create($new);
            $created = true;
            $restorer->restore($path, $new);
            $swap->rename($swap->database(), $old);
            try {
                $swap->rename($new, $swap->database());
            } catch (Throwable $failure) {
                $swap->rename($old, $swap->database());
                throw $failure;
            }
        } catch (Throwable $failure) {
            if ($created) {
                $this->discard($swap, $new);
            }
            $this->error(sprintf('Restore failed: %s. The database in use is unchanged; `docker compose logs postgres` has the details.', $failure->getMessage()));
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

    private function refuse(string $reason): int
    {
        $this->error($reason.' Nothing was changed.');
        $this->log('restore.refused', [], 'error');

        return SymfonyCommand::FAILURE;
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
