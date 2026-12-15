<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

use App\Privacy\EmailNormalizer;

/**
 * The name of a share made from a Plex library (task 22b). The default name comes from the
 * title of the library, which Plex lets anybody choose: control characters, a line break
 * or an address in it must not reach the share list or the audit log. The title is
 * cleaned before it is cut, and the cut result is checked again.
 */
final class ShareName
{
    public const MAX = 80;

    /** The title cleaned and cut: spaces collapsed, no control or format character, at most 80 characters. */
    public static function clean(string $title): string
    {
        $spaced = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $title);
        $cleaned = trim((string) preg_replace('/\p{C}/u', '', $spaced));

        return trim(mb_substr($cleaned, 0, self::MAX));
    }

    /** Can $name be a share name? Not empty, short enough, no control character, no address. */
    public static function valid(string $name): bool
    {
        return $name !== ''
            && mb_strlen($name) <= self::MAX
            && preg_match('/\p{C}/u', $name) !== 1
            && ! EmailNormalizer::containsAddress($name);
    }
}
