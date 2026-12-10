<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The limit on failed token checks at the satellite routes (N13, task 18):
 * after 10 failed checks from one source address within 5 minutes, that
 * address is locked out of `/api/v1/satellite/*` for 5 minutes (429) and the
 * lock is logged once (`satellite.auth_throttled`).
 *
 * - Per address: another address is untouched.
 * - A failed check is an answer 401 of the token path; a valid request is no
 *   failure, and does not count against the address.
 * - While an address is locked, a request with a valid satellite token still
 *   passes ("valid requests are unaffected"): the request goes through the
 *   sign-in, and only a failed check is answered 429 instead of 401. So an
 *   attacker cannot keep a satellite offline by sharing its address. A failure
 *   during the lock is not counted again and does not extend the lock.
 *
 * Its own middleware ahead of `auth:sanctum`, like LimitTokenPathByAddress:
 * Laravel sorts a `throttle:` entry behind the sign-in, and the failure has to
 * be seen after it. It does nothing outside `/api/v1/satellite/*`.
 */
final class LimitSatelliteAuthFailures
{
    public const FAILURES = 10;

    public const WINDOW_SECONDS = 300;

    public const LOCK_SECONDS = 300;

    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/satellite/*')) {
            return $next($request);
        }

        $address = (string) $request->ip();
        $lock = self::lockKey($address);

        $locked = $this->limiter->tooManyAttempts($lock, 1);

        $response = $next($request);

        if ($response->getStatusCode() !== 401) {
            return $response;
        }

        if ($locked) {
            return response()->json(['message' => 'too_many_attempts'], 429, [
                'Retry-After' => (string) $this->limiter->availableIn($lock),
            ]);
        }

        $this->failed($address);

        return $response;
    }

    private function failed(string $address): void
    {
        $key = self::failureKey($address);
        $this->limiter->hit($key, self::WINDOW_SECONDS);

        if ($this->limiter->attempts($key) >= self::FAILURES) {
            $this->limiter->hit(self::lockKey($address), self::LOCK_SECONDS);
            $this->limiter->clear($key);
            $this->audit->record(AuditAction::SatelliteAuthThrottled, Actor::guest(), null, [
                'address' => $address,
                'failures' => self::FAILURES,
                'locked_for_seconds' => self::LOCK_SECONDS,
            ]);
        }
    }

    public static function failureKey(string $address): string
    {
        return 'satellite-auth-failures:'.$address;
    }

    public static function lockKey(string $address): string
    {
        return 'satellite-auth-lock:'.$address;
    }
}
