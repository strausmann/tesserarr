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
 *
 * raise() is the one way a change ends what is signed in (ADR-0030): a lock, a
 * redeemed recovery link, a new password, a factor reset. "Remember me" goes
 * with it, or it would start a new session with the new number.
 */
final class SignInEpoch
{
    public const SESSION_KEY = 'auth.sign_in_epoch';

    public static function remember(Session $session, User $user): void
    {
        // The number the account had when it was authenticated or raised, never a fresh read: a change
        // that commits in between has to end this session too.
        $session->put(self::SESSION_KEY, (int) ($user->getAttributes()['sign_in_epoch'] ?? 0));
    }

    public static function raise(User $user): void
    {
        $row = DB::selectOne('update users set remember_token = null, sign_in_epoch = sign_in_epoch + 1 where id = ? returning sign_in_epoch', [$user->getKey()]);
        $user->forceFill(['remember_token' => null, 'sign_in_epoch' => (int) ($row->sign_in_epoch ?? 0)]);
        $user->syncOriginalAttributes(['remember_token', 'sign_in_epoch']);
    }

    /**
     * A sign-in that loaded the account before the number was raised writes a new "remember me" afterwards, which
     * would outlive the change: it is taken back.
     */
    public static function withdrawStaleRemember(User $user): void
    {
        DB::table('users')->where('id', $user->getKey())
            ->where('sign_in_epoch', '<>', (int) ($user->getAttributes()['sign_in_epoch'] ?? 0))
            ->update(['remember_token' => null]);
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
