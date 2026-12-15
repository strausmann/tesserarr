<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Setup;

/**
 * The page a setup step sends the browser back to once the person has saved on
 * the page it opened (`?return=/first-run`, task 22a).
 *
 * Only a path of this application is accepted: it starts with one slash and
 * is made of the few characters a path of ours uses. Anything that a browser
 * could read as another site ("//host", "/\host", "https://host", an encoded
 * slash, a line break) or that is longer than any page address of ours is
 * dropped, and the save goes where it goes without the setup.
 */
final class ReturnPath
{
    private const MAX_LENGTH = 200;

    /** One slash, then characters of a path and an optional query; no "%", no backslash, no space. */
    private const PATTERN = '#\A/(?![/\\\\])[A-Za-z0-9._~:/\-]*(?:\?[A-Za-z0-9._~:/=&\-]*)?\z#';

    public static function parse(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || strlen($value) > self::MAX_LENGTH) {
            return null;
        }

        return preg_match(self::PATTERN, $value) === 1 ? $value : null;
    }
}
