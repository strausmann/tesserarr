<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use Illuminate\Support\Facades\Cache;

/**
 * Uses a value up that a session holds for one use (ADR-0043). Two requests of one session can both read it before
 * either saves, so the session alone cannot decide which of them it was: an atomic add in the shared cache does.
 *
 * Claim only after the value was checked against what the request brought, so that nobody spends a value with a
 * wrong answer; and for at least as long as the value would count.
 */
final class SingleUse
{
    /** True for exactly one caller per $kind and $value within $seconds. */
    public static function claim(string $kind, string $value, int $seconds): bool
    {
        return Cache::add('session.used.'.$kind.'.'.hash('sha256', $value), true, $seconds);
    }

    /** For a value that lives as long as the session that holds it. */
    public static function forSessionLifetime(): int
    {
        return (int) config('session.lifetime') * 60 + 300;
    }
}
