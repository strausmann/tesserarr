<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Remembers, next to the backups, which migrations had run before an upgrade
 * started, which backup holds that state and when it was taken. The file is
 * written before the migrations and removed by every run that ends with nothing
 * left to migrate. If it is still there and more migrations have run than it
 * names, an upgrade stopped half-way: a backup taken now is not the state
 * before the upgrade.
 *
 * After a restore the migrations match the remembered ones again, so nothing
 * has to be removed by hand.
 */
final class UpgradeMarker
{
    private const FILE = 'upgrade-in-progress.json';

    private readonly string $path;

    public function __construct(string $directory)
    {
        $this->path = rtrim($directory, '/').'/'.self::FILE;
    }

    /**
     * The backup from before an upgrade that stopped half-way, or null when the
     * database holds no half-finished upgrade.
     *
     * @param  list<string>  $ran  the migrations that have run by now
     * @return array{backup: string, at: CarbonImmutable}|null
     */
    public function halfFinishedSince(array $ran): ?array
    {
        $state = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : null;
        if (! is_array($state) || ! is_array($state['ran'] ?? null) || ! is_string($state['backup'] ?? null) || ! is_string($state['at'] ?? null)) {
            return null;
        }
        $added = array_diff($ran, $state['ran']);
        $missing = array_diff($state['ran'], $ran);
        if ($added === [] || $missing !== []) {
            return null;
        }
        try {
            $at = CarbonImmutable::parse($state['at']);
        } catch (Throwable) {
            return null;
        }

        return ['backup' => $state['backup'], 'at' => $at];
    }

    /**
     * @param  list<string>  $ran
     * @param  CarbonImmutable  $at  when the backup was started
     *
     * @throws BackupFailed when the file cannot be written
     */
    public function begin(array $ran, string $backup, CarbonImmutable $at): void
    {
        $temporary = $this->path.'.tmp';
        $json = json_encode(['ran' => $ran, 'backup' => $backup, 'at' => $at->toIso8601String()], JSON_THROW_ON_ERROR);
        if (@file_put_contents($temporary, $json) !== strlen($json) || ! @rename($temporary, $this->path)) {
            throw new BackupFailed('the backup directory is not writable');
        }
    }

    public function finish(): bool
    {
        // The path is the configured backup folder plus a fixed name.
        return ! is_file($this->path) || @unlink($this->path); // nosemgrep: php.lang.security.unlink-use.unlink-use
    }
}
