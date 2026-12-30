<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use App\Database\MigrationLockLost;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * The directory of the backups written before a migration.
 *
 * File names are `pre-migrate-<UTC timestamp with microseconds>-<8 random hex>-
 * <app version>.dump`, so sorting by name sorts by age and two runs in the same
 * moment still get two names. Every file is created with the mode 0600; only
 * files matching that pattern (or its `.partial`) are ever deleted, and only
 * through deleteOwnFile().
 *
 * A backup taken while an upgrade is half finished ends in `-mid-upgrade.dump`
 * (CompleteState says when). It does not count against the kept backups and never
 * displaces one from before an upgrade; only the newest of its kind stays.
 */
final class PreMigrateBackups
{
    public const KEEP = 5;

    public const KEEP_MIN = 1;

    public const KEEP_MAX = 50;

    public const MID_UPGRADE = '-mid-upgrade';

    private const PATTERN = '/^pre-migrate-\d{8}T\d{6}\.\d{6}Z-[0-9a-f]{8}-[A-Za-z0-9._-]+\.dump$/';

    private const DESCRIBE = '/^pre-migrate-(\d{8}T\d{6})\.\d{6}Z-[0-9a-f]{8}-([A-Za-z0-9._-]+)\.dump$/';

    /** The unfinished file of a backup: the backup name plus `.partial`. */
    private const PARTIAL_PATTERN = '/^pre-migrate-\d{8}T\d{6}\.\d{6}Z-[0-9a-f]{8}-[A-Za-z0-9._-]+\.dump\.partial$/';

    private readonly string $directory;

    /**
     * The directory is normalised once (trailing slashes removed, `/` stays
     * `/`, resolved with realpath() when it exists), so deleteOwnFile() can
     * compare it with dirname() of a file inside it.
     */
    public function __construct(string $directory)
    {
        $trimmed = rtrim($directory, '/');
        $normalised = $trimmed === '' && $directory !== '' ? '/' : $trimmed;
        $resolved = $normalised !== '' ? realpath($normalised) : false;

        $this->directory = $resolved !== false ? $resolved : $normalised;
    }

    /**
     * pg_dump writes to `<name>.partial`, outside the rotation pattern; only a
     * complete, non-empty dump gets its final name, through link() plus unlink():
     * link() is atomic and fails when the name exists, so a finished backup is
     * never overwritten. Where the file system has no hard links, the existence
     * check plus rename() runs under the migration lock instead. Whatever goes
     * wrong, the partial file is removed, so an aborted run never counts as a
     * backup.
     *
     * $locked says whether the session that took the migration lock still holds
     * it. It is asked before the stale partial files are removed, as without the
     * lock one of them may be another run's dump in progress, and again once the
     * dump has ended. Its connection does not reconnect, so a yes then means the
     * lock was held for the whole dump and no other run changed the database
     * under it. A lock lost between that answer
     * and the rename does no harm: the dump is taken by then. Without the lock
     * the dump is discarded.
     *
     * @param  (Closure(): bool)|null  $locked
     *
     * @throws BackupFailed when the dump fails, is aborted or leaves an empty file
     * @throws MigrationLockLost when the lock is gone, before the dump or after a successful one
     */
    public function write(DatabaseDumper $dumper, string $version, bool $midUpgrade = false, ?Closure $locked = null): BackupFile
    {
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new BackupFailed('the backup directory cannot be created');
        }

        if ($locked !== null && ! $locked()) {
            throw new MigrationLockLost;
        }
        $this->removeStalePartials();

        $path = $this->directory.'/'.$this->name($version, $midUpgrade);
        $partial = $path.'.partial';
        // @phpstan-ignore disallowed.function (only tesserarr:migrate writes backups, a one-off command and never a request; the old mask is restored below)
        $previous = umask(0077);
        try {
            if (@touch($partial) === false) {
                throw new BackupFailed('the backup directory is not writable');
            }
            @chmod($partial, 0600);
            $dumper->dump($partial);

            clearstatcache(true, $partial);
            $bytes = is_file($partial) ? (int) filesize($partial) : 0;
            if ($bytes === 0) {
                throw new BackupFailed('the backup is empty');
            }
            @chmod($partial, 0600);
            if ($locked !== null && ! $locked()) {
                throw new MigrationLockLost;
            }
            if (file_exists($path) || is_link($path)) {
                throw new BackupFailed('a backup with this name exists already');
            }
            if (@link($partial, $path)) {
                $this->deleteOwnFile(basename($partial));
            } elseif (! @rename($partial, $path)) {
                // No hard links on this file system: rename() after the check
                // above, under the migration lock, so no other run creates the name.
                throw new BackupFailed('the backup could not get its final name');
            }
        } catch (Throwable $failure) {
            $this->deleteOwnFile(basename($partial));
            throw $failure instanceof BackupFailed || $failure instanceof MigrationLockLost
                ? $failure
                : new BackupFailed('the dump was aborted ('.$failure::class.')', previous: $failure);
        } finally {
            // @phpstan-ignore disallowed.function (restores the mask of the one-off tesserarr:migrate run)
            umask($previous);
        }

        return new BackupFile($path, $bytes);
    }

    /**
     * Removes the `.partial` files a hard-killed earlier run left behind
     * (SIGKILL, OOM, host restart): they never count as backups, but would fill
     * the disk. Safe because the caller holds the MigrationLock, so no other run
     * is writing one. Only regular files matching PARTIAL_PATTERN go; symlinks
     * and every other file stay. Logged with names and count, never contents.
     *
     * @return list<string> the names of the removed files
     */
    public function removeStalePartials(): array
    {
        $removed = [];
        foreach (scandir($this->directory) ?: [] as $name) {
            if (preg_match(self::PARTIAL_PATTERN, $name) === 1 && $this->deleteOwnFile($name)) {
                $removed[] = $name;
            }
        }
        if ($removed !== []) {
            Log::warning('migrate.partials_removed', [
                'origin' => 'cli',
                'command' => 'tesserarr:migrate',
                'count' => count($removed),
                'files' => $removed,
            ]);
        }

        return $removed;
    }

    /**
     * The moment (UTC) and the app version a backup name carries, or null when the name is not
     * one of an own, finished backup (a `.partial` file and everything else).
     *
     * @return array{created_at: CarbonImmutable, app_version: string}|null
     */
    public static function describe(string $name): ?array
    {
        if (preg_match(self::PATTERN, $name) !== 1 || preg_match(self::DESCRIBE, $name, $m) !== 1) {
            return null;
        }
        $at = CarbonImmutable::createFromFormat('Ymd\THis', $m[1], 'UTC');

        return $at === null ? null : ['created_at' => $at, 'app_version' => $m[2]];
    }

    /**
     * The configured number of backups to keep: a whole number from KEEP_MIN to
     * KEEP_MAX, given as an integer or a string of digits (from the environment).
     *
     * @throws InvalidArgumentException for anything else
     */
    public static function keep(mixed $value): int
    {
        $number = match (true) {
            is_int($value) => $value,
            is_string($value) && preg_match('/^[0-9]{1,3}$/', $value) === 1 => (int) $value,
            default => null,
        };
        if ($number === null || $number < self::KEEP_MIN || $number > self::KEEP_MAX) {
            throw new InvalidArgumentException(sprintf(
                'TESSERARR_BACKUP_KEEP must be a whole number from %d to %d',
                self::KEEP_MIN,
                self::KEEP_MAX,
            ));
        }

        return $number;
    }

    /**
     * Removes all but the newest $keep backups from before an upgrade, and all
     * but the newest one taken during a half-finished upgrade.
     *
     * @return list<string> the names of the removed files
     */
    public function prune(int $keep = self::KEEP): array
    {
        $complete = array_values(array_filter($this->names(), static fn (string $name): bool => ! self::isMidUpgrade($name)));

        return [
            ...$this->delete(array_slice($complete, 0, max(0, count($complete) - $keep))),
            ...$this->pruneMidUpgrade(),
        ];
    }

    /**
     * Removes all but the newest backup taken during a half-finished upgrade, so
     * repeated attempts do not fill the disk.
     *
     * @return list<string> the names of the removed files
     */
    public function pruneMidUpgrade(): array
    {
        return $this->delete(array_slice(array_values(array_filter($this->names(), self::isMidUpgrade(...))), 0, -1));
    }

    /**
     * @param  list<string>  $names
     * @return list<string> the names of the removed files
     */
    private function delete(array $names): array
    {
        return array_values(array_filter($names, $this->deleteOwnFile(...)));
    }

    /**
     * The finished backups in the directory, oldest first.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = array_values(array_filter(
            is_dir($this->directory) ? (scandir($this->directory) ?: []) : [],
            fn (string $name): bool => preg_match(self::PATTERN, $name) === 1,
        ));
        sort($names);

        return $names;
    }

    /**
     * The backups in the order to offer them: the complete ones, newest first,
     * then those of a half finished upgrade, newest first.
     *
     * @return list<array{name: string, taken: string, state: string}>
     */
    public function offered(): array
    {
        $newestFirst = array_reverse($this->names());
        $ordered = [
            ...array_filter($newestFirst, static fn (string $name): bool => ! self::isMidUpgrade($name)),
            ...array_filter($newestFirst, self::isMidUpgrade(...)),
        ];

        return array_map(static function (string $name): array {
            $described = self::describe($name);

            return [
                'name' => $name,
                'taken' => $described === null ? 'unknown' : $described['created_at']->format('Y-m-d H:i:s \\U\\T\\C'),
                'state' => self::isMidUpgrade($name) ? 'half-finished upgrade' : 'complete',
            ];
        }, $ordered);
    }

    public static function isMidUpgrade(string $name): bool
    {
        return str_ends_with($name, self::MID_UPGRADE.'.dump');
    }

    /**
     * The full path of a finished, non-empty backup in the directory, or null.
     * $given is its file name or its path; anything else is refused.
     */
    public function find(string $given): ?string
    {
        $name = basename($given);
        $path = $this->directory.'/'.$name;
        if (($given !== $name && $given !== $path) || preg_match(self::PATTERN, $name) !== 1) {
            return null;
        }

        return ! is_link($path) && is_file($path) && filesize($path) > 0 ? $path : null;
    }

    /**
     * The one place that deletes a file. It deletes only a regular file directly
     * in the backup directory whose name is an own backup or its `.partial`: no
     * directory separator, no symlink, nothing else.
     */
    public function deleteOwnFile(string $name): bool
    {
        if ($name === '' || strpbrk($name, "/\\\0") !== false || $name !== basename($name)) {
            return false;
        }
        if (preg_match(self::PATTERN, $name) !== 1 && preg_match(self::PARTIAL_PATTERN, $name) !== 1) {
            return false;
        }
        $path = $this->directory.'/'.$name;
        if (is_link($path) || ! is_file($path) || dirname($path) !== $this->directory) {
            return false;
        }

        // The name is checked above against the own fixed patterns, without any
        // separator, so it cannot point outside the backup directory.
        return @unlink($path); // nosemgrep: php.lang.security.unlink-use.unlink-use
    }

    private function name(string $version, bool $midUpgrade): string
    {
        $safe = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $version);

        return sprintf(
            'pre-migrate-%s-%s-%s%s.dump',
            Carbon::now('UTC')->format('Ymd\THis.u\Z'),
            bin2hex(random_bytes(4)),
            $safe === '' ? 'unknown' : $safe,
            $midUpgrade ? self::MID_UPGRADE : '',
        );
    }
}
