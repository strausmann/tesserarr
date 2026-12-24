<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Throttle\AddressKey;
use App\Providers\AppServiceProvider;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The per-address limit of the token path, before the token is looked up:
 * a flood of made-up bearers is cut off before Sanctum reads the token table.
 *
 * It does touch the cache, though: the counter lives in the store of
 * CACHE_STORE, and with the default `database` store every request costs one
 * query on the cache table (and one write for the hit). The claim is only that
 * the token lookup does not happen.
 *
 * The count is per client address. Behind a reverse proxy that
 * TESSERARR_TRUSTED_PROXIES does not name, every client has the address of the
 * proxy and they all share one bucket: 600 bad requests a minute from anyone
 * lock out every token client. The self-test check `proxy` warns about it
 * (App\Support\SelfTest\ProxyNotice).
 *
 * Its own middleware and not `throttle:`, on purpose: Laravel sorts
 * ThrottleRequests behind the authentication middleware (middleware
 * priority), so a `throttle:` entry would run after Sanctum's lookup.
 */
final class LimitTokenPathByAddress
{
    public function __construct(private readonly RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = self::key((string) $request->ip());

        if ($this->limiter->tooManyAttempts($key, AppServiceProvider::TOKEN_API_PER_ADDRESS)) {
            return response()->json(['message' => 'too_many_requests'], 429, [
                'Retry-After' => (string) $this->limiter->availableIn($key),
            ]);
        }

        $this->limiter->hit($key, 60);

        return $next($request);
    }

    public static function key(string $address): string
    {
        return 'token-api-address:'.AddressKey::of($address);
    }
}
