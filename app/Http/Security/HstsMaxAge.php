<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Security;

use Psr\Log\LoggerInterface;

/**
 * What TESSERARR_HSTS_MAX_AGE means (ADR-0023, point 5).
 *
 * Only a whole number of seconds, 0 or more, is a value. Everything else sends nothing: not set and empty on
 * purpose, anything else (a unit like "300s", a sign, a fraction, a word) as a mistake the operator is told about
 * (the self-test and the log). A negative number is never read as 0: 0 is the withdrawal of HSTS, and a slip of the
 * sign must not withdraw what a browser remembers.
 */
final class HstsMaxAge
{
    /** The seconds for the header, or null when the operator asks for none (or asks wrongly). */
    public static function parse(mixed $raw): ?int
    {
        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }
        $text = trim((string) $raw);

        return preg_match('/^\d{1,18}$/', $text) === 1 ? (int) $text : null;
    }

    /** The message of the warning in the log; the value is not part of it. */
    public const WARNING = 'TESSERARR_HSTS_MAX_AGE is not a whole number of seconds (for example 300): no Strict-Transport-Security header is sent. Set a number, or remove the variable.';

    /** Writes the warning when the setting is a mistake; returns whether it did. */
    public static function warn(LoggerInterface $log, mixed $raw): bool
    {
        if (! self::isMistake($raw)) {
            return false;
        }
        $log->warning(self::WARNING);

        return true;
    }

    /** Whether something was set that is not a value: not empty, and not a whole number of seconds. */
    public static function isMistake(mixed $raw): bool
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return false;
        }

        return self::parse($raw) === null;
    }
}
