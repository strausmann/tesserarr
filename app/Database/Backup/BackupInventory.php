<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use Closure;

/**
 * The list of the backups `tesserarr:migrate` writes before a migration, for
 * the status page (task 19; the Status.dc.html part "Sicherungen vor
 * Migrationen"): the own finished files (PreMigrateBackups::describe), newest
 * first, with date, app version and size; their sum; how many are kept; how
 * much room is left in the folder. A warning says when nothing can be written
 * (`not_writable`: the folder is missing or read-only) or when the room is
 * under twice the size of the newest backup (`low_space`: the next one might
 * not fit, and the migration then does not run).
 *
 * It only lists. It reads no file, opens none and names no path: the dumps hold
 * every table, so they are neither shown nor offered for download.
 */
final class BackupInventory
{
    /** @var Closure(string): (float|false) */
    private readonly Closure $freeSpace;

    /**
     * @param  (Closure(string): (float|false))|null  $freeSpace  the free bytes of a folder; a test replaces it
     */
    public function __construct(
        private readonly string $directory,
        private readonly int $keep,
        ?Closure $freeSpace = null,
    ) {
        $this->freeSpace = $freeSpace ?? static fn (string $dir): float|false => @disk_free_space($dir);
    }

    /**
     * @return array{files: list<array{name: string, created_at: string, app_version: string, bytes: int}>, total_bytes: int, keep: int, free_bytes: int|null, writable: bool, warning: string|null}
     */
    public function read(): array
    {
        $isDir = is_dir($this->directory);
        $files = [];
        if ($isDir) {
            foreach (scandir($this->directory) ?: [] as $name) {
                $described = PreMigrateBackups::describe($name);
                $path = $this->directory.'/'.$name;
                if ($described === null || is_link($path) || ! is_file($path)) {
                    continue;
                }
                $files[] = [
                    'name' => $name,
                    'created_at' => $described['created_at']->toIso8601String(),
                    'app_version' => $described['app_version'],
                    'bytes' => (int) filesize($path),
                ];
            }
        }
        // The names sort by age (timestamp, then random part): newest first.
        usort($files, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));

        $free = $isDir ? ($this->freeSpace)($this->directory) : false;
        $freeBytes = $free === false ? null : (int) $free;
        $writable = $isDir && is_writable($this->directory);

        $warning = null;
        if (! $writable) {
            $warning = 'not_writable';
        } elseif ($files !== [] && $freeBytes !== null && $freeBytes < 2 * $files[0]['bytes']) {
            $warning = 'low_space';
        }

        return [
            'files' => $files,
            'total_bytes' => array_sum(array_column($files, 'bytes')),
            'keep' => $this->keep,
            'free_bytes' => $freeBytes,
            'writable' => $writable,
            'warning' => $warning,
        ];
    }
}
