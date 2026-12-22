<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

/**
 * The folders no media share may point at, in or above (task 22b). A Plex server
 * hands out paths from outside and a typo is easy: a ticked row must never
 * share `/etc` or the backup folder of Tesserarr itself.
 *
 * A path is forbidden when it is equal to, below or above (an ancestor of) an
 * entry, compared on segment borders: `/usr2` is not below `/usr`. The entries are
 * the system folders and the folders Tesserarr itself uses (application, storage,
 * database, backups, writable paths); they are normalised with `realpath` as well, so an
 * application that lives behind a symlink is still hit. Because every entry lies
 * below `/`, `/` and `/var` are ancestors and refused too.
 */
final class ForbiddenRoots
{
    public const SYSTEM = ['/bin', '/boot', '/dev', '/etc', '/lib', '/lib64', '/proc', '/root', '/run', '/sbin', '/sys', '/usr', '/var/backups', '/var/cache', '/var/lib', '/var/log', '/var/spool', '/data/caddy', '/config/caddy'];

    /** Is $realPath (a path already resolved with realpath) forbidden? */
    public function forbids(string $realPath): bool
    {
        $path = self::normalise($realPath);
        foreach ($this->entries() as $entry) {
            if (self::covers($entry, $path) || self::covers($path, $entry)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> every entry, as text and (when it exists) as real path */
    public function entries(): array
    {
        $configured = [
            base_path(),
            storage_path(),
            database_path(),
            config('tesserarr.backup.dir'),
            ...array_values((array) config('tesserarr.selftest.writable_paths', [])),
        ];
        $entries = [];
        foreach ([...self::SYSTEM, ...$configured] as $entry) {
            if (! is_string($entry) || $entry === '' || $entry[0] !== '/') {
                continue;
            }
            $text = self::normalise($entry);
            $entries[$text] = true;
            $real = realpath($text);
            if ($real !== false) {
                $entries[self::normalise($real)] = true;
            }
        }

        return array_keys($entries);
    }

    /** Is $inner equal to $outer or below it, on segment borders? */
    public static function covers(string $outer, string $inner): bool
    {
        return $outer === '/' || $inner === $outer || str_starts_with($inner, $outer.'/');
    }

    private static function normalise(string $path): string
    {
        $trimmed = rtrim($path, '/');

        return $trimmed === '' ? '/' : $trimmed;
    }
}
