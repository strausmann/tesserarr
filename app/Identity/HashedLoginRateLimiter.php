<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Http\Throttle\AddressKey;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

/**
 * Fortify's login limiter with a key that names nobody. Fortify counts a
 * failed attempt in AttemptToAuthenticate with `lower(login)|ip` as the
 * cache key even when the route throttle does the limiting; with the
 * database cache store that key, and with it the name or address, would be
 * stored in clear text (Sichtprüfung R1). Bound in place of Fortify's class.
 */
final class HashedLoginRateLimiter extends LoginRateLimiter
{
    protected function throttleKey(Request $request)
    {
        return 'fortify-login:'.LoginResolver::throttleKey((string) $request->input(Fortify::username())).'|'.AddressKey::of((string) $request->ip());
    }
}
