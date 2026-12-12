<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * Signs an account out of every session at once, whatever the session
 * driver (task 12, review round 1, M5): each sign-in writes the account's
 * `sign_in_epoch` into its session; raising the number in the database makes
 * every older session outdated (SignOutLockedAccount ends it). A session
 * without a number counts as epoch 0.
 */
final class SignInEpoch
{
    public const SESSION_KEY = 'auth.sign_in_epoch';

    public static function remember(Session $session, User $user): void
    {
        $session->put(self::SESSION_KEY, self::current($user));
    }

    public static function outdated(Session $session, User $user): bool
    {
        $stored = $session->get(self::SESSION_KEY, 0);

        return (is_int($stored) ? $stored : 0) !== self::current($user);
    }

    /** Read from the database, not from the account the guard holds. */
    private static function current(User $user): int
    {
        return (int) DB::table('users')->where('id', $user->getKey())->value('sign_in_epoch');
    }
}
