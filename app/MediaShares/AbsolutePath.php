<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

/**
 * The one way a path is kept in a media share (a root path, a path mapping):
 * absolute, no NUL byte, no `.` or `..` segment, one slash between segments
 * and none at the end. Purely textual: whether the folder exists and may be
 * read is PathResolver's question, asked where it matters.
 */
final class AbsolutePath
{
    /** What fits the column of the root path. */
    public const MAX_LENGTH = 4096;

    /**
     * @throws InvalidMediaShare when $path is not such a path
     */
    public static function clean(mixed $path): string
    {
        if (! is_string($path) || $path === '' || strlen($path) > self::MAX_LENGTH || str_contains($path, "\0") || $path[0] !== '/') {
            throw new InvalidMediaShare('A path must be an absolute path without a NUL byte, at most '.self::MAX_LENGTH.' bytes long.');
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                continue;
            }
            if ($segment === '.' || $segment === '..') {
                throw new InvalidMediaShare('A path must not contain "." or ".." segments.');
            }
            $segments[] = $segment;
        }

        return '/'.implode('/', $segments);
    }
}
