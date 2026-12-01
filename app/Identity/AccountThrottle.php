<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Models\User;
use App\Privacy\PiiKeys;
use Illuminate\Cache\RateLimiter;

/**
 * The limit of an account across all its sign-in names (security review of
 * task 11, task review I1): 5 failed password attempts a minute from one
 * address, 20 an hour from anywhere, counted whether the account was named by
 * its username or by its confirmed address.
 *
 * Invisible on purpose. Once it is reached, a sign-in of this account fails
 * with the answer of a wrong password (same message, status and timebox),
 * even with the right password, until the window has passed. A 429 here
 * would differ between "this address is this username's" and "it is not",
 * and so name the owner of an address. The visible 429 comes only from limits
 * every name has the same way (LoginResolver::throttleKey, the address).
 *
 * The key is an HMAC of the account id, never the id.
 */
final class AccountThrottle
{
    public const PER_MINUTE = 5;

    public const PER_HOUR = 20;

    public function __construct(private readonly RateLimiter $limiter) {}

    public function reached(User $user, string $ip): bool
    {
        return $this->limiter->tooManyAttempts($this->minute($user, $ip), self::PER_MINUTE)
            || $this->limiter->tooManyAttempts($this->hour($user), self::PER_HOUR);
    }

    public function failed(User $user, string $ip): void
    {
        $this->limiter->hit($this->minute($user, $ip), 60);
        $this->limiter->hit($this->hour($user), 3600);
    }

    public function succeeded(User $user, string $ip): void
    {
        $this->limiter->clear($this->minute($user, $ip));
    }

    private function account(User $user): string
    {
        return hash_hmac('sha256', 'user|'.$user->getKey(), app(PiiKeys::class)->blindIndex);
    }

    private function minute(User $user, string $ip): string
    {
        return 'account-address:'.$this->account($user).'|'.$ip;
    }

    private function hour(User $user): string
    {
        return 'account:'.$this->account($user);
    }
}
