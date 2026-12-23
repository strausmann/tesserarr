<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Throttle\AddressKey;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
 *   attacker cannot keep a satellite offline by sharing its address.
 * - Why a valid token may pass: a satellite token is a Sanctum plain-text token,
 *   `tsr_` plus 40 random characters of [A-Za-z0-9] (Str::random(40), about
 *   238 bits), so guessing one is infeasible. The lock bounds noise and log
 *   flooding, not entropy.
 * - A failed check during the lock extends it: the 5 minutes start again. A
 *   repeated lock of the same address within an hour doubles its length
 *   (5, 10, 20, 40 minutes, then 60 at most).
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

    public const MAX_LOCK_SECONDS = 3600;

    public const STRIKE_WINDOW_SECONDS = 3600;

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
            // Keeps the lock running while the address keeps guessing.
            // The length of the running lock, not the strike counter: that one may have run out already.
            $current = Cache::get(self::lengthKey($address));
            $this->lock($address, max(self::lockSeconds($this->limiter->attempts(self::strikeKey($address))), is_int($current) ? $current : 0));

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
            $this->limiter->hit(self::strikeKey($address), self::STRIKE_WINDOW_SECONDS);
            $seconds = self::lockSeconds($this->limiter->attempts(self::strikeKey($address)));
            $this->lock($address, $seconds);
            $this->limiter->clear($key);
            $this->audit->record(AuditAction::SatelliteAuthThrottled, Actor::guest(), null, [
                'address' => $address,
                'failures' => self::FAILURES,
                'locked_for_seconds' => $seconds,
            ]);
        }
    }

    /** Starts the lock over with the given length. */
    private function lock(string $address, int $seconds): void
    {
        $this->limiter->clear(self::lockKey($address));
        $this->limiter->hit(self::lockKey($address), $seconds);
        Cache::put(self::lengthKey($address), $seconds, $seconds);
    }

    public static function lengthKey(string $address): string
    {
        return 'satellite-auth-lock-length:'.AddressKey::of($address);
    }

    /** The lock after the n-th lock of an address within the strike window: 5 minutes, doubled each time, 1 hour at most. */
    public static function lockSeconds(int $strikes): int
    {
        return min(self::MAX_LOCK_SECONDS, self::LOCK_SECONDS * (2 ** max(0, $strikes - 1)));
    }

    public static function strikeKey(string $address): string
    {
        return 'satellite-auth-strikes:'.AddressKey::of($address);
    }

    public static function failureKey(string $address): string
    {
        return 'satellite-auth-failures:'.AddressKey::of($address);
    }

    public static function lockKey(string $address): string
    {
        return 'satellite-auth-lock:'.AddressKey::of($address);
    }
}
