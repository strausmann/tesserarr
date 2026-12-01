<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Models\User;
use App\Privacy\PiiKeys;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * The limit of an account across all its sign-in names (security review of
 * task 11, task review I1): 5 password attempts a minute from one address,
 * 20 an hour from anywhere, counted whether the account was named by its
 * username or by its confirmed address.
 *
 * Invisible on purpose. Past it, a sign-in fails with the answer of a wrong
 * password (same message, status and timebox), even with the right password,
 * until the window has passed. A 429 here would differ between "this address
 * is this username's" and "it is not". The visible 429 comes only from limits
 * every name has the same way (LoginResolver::throttleKey, the address).
 *
 * Counted before the password is checked (security review, round 1): admit()
 * increments atomically and decides from the count it gets back, so a burst
 * of parallel guesses gets at most the limit's number of password checks. A
 * name that finds no account is counted the same way, under the key of what
 * was typed, so counting tells nothing about whether an account exists. A
 * successful sign-in resets only the minute of this account from this
 * address (forget, never a decrement). The hour of the account counts every
 * attempt, the successful ones too, and runs out on its own: a success,
 * whoever brings it, opens no further guesses against the account.
 *
 * Fixed windows, one key per window (the window's number is part of the
 * key), each stored for two windows: a counter is only ever written while
 * its window runs, so it cannot have expired when it is incremented. A
 * decrement or increment on an expired key would, depending on the store,
 * leave a counter without expiry (ArrayStore::increment() and Redis INCR
 * create one) and lock the account for good (security review, round 1).
 *
 * Keys are HMACs, never the id or the name.
 */
final class AccountThrottle
{
    public const PER_MINUTE = 5;

    public const PER_HOUR = 20;

    private const PREFIX = 'sign-in-limit:';

    public function __construct(private readonly Cache $cache) {}

    /** Counts this attempt; whether it may check the password. */
    public function admit(?User $user, string $login, string $ip): bool
    {
        $subject = $this->subject($user, $login);
        $minute = $this->count($this->minute($subject, $ip), 60);
        $hour = $this->count($this->hour($subject), 3600);

        return $minute <= self::PER_MINUTE && $hour <= self::PER_HOUR;
    }

    /** A successful sign-in: the minute of this account from this address starts over; the hour stays. */
    public function succeeded(User $user, string $login, string $ip): void
    {
        $this->cache->forget($this->minute($this->subject($user, $login), $ip));
    }

    private function minute(string $subject, string $ip): string
    {
        return self::PREFIX.'account-address:'.$subject.'|'.$ip.'|'.intdiv(now()->getTimestamp(), 60);
    }

    private function hour(string $subject): string
    {
        return self::PREFIX.'account:'.$subject.'|'.intdiv(now()->getTimestamp(), 3600);
    }

    /**
     * Adds one to the counter of $key and returns the new value, atomically:
     * the counter of the window is made with add() (stored for two windows),
     * the count is the store's increment (with the database store a row lock,
     * DatabaseStore::incrementOrDecrement()). The loop covers a counter that
     * a successful sign-in forgot between add() and increment(). Not RateLimiter::increment(): it puts the counter back to 1
     * when it saw itself as the first, which two parallel first attempts can
     * both do.
     */
    private function count(string $key, int $seconds): int
    {
        for ($try = 0; $try < 3; $try++) {
            $this->cache->add($key, 0, 2 * $seconds);
            $value = $this->cache->increment($key);
            if ($value !== false) {
                return (int) $value;
            }
            // Expired between add() and increment(): a new window.
        }

        return PHP_INT_MAX;
    }

    private function subject(?User $user, string $login): string
    {
        return $user !== null
            ? hash_hmac('sha256', 'user|'.$user->getKey(), app(PiiKeys::class)->blindIndex)
            : LoginResolver::throttleKey($login);
    }
}
