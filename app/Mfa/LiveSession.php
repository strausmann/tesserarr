<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;

/**
 * "Lock the account row, then check the session": the one step of every way that gives a signed-in account a new access
 * (S1/S2/I3 of the review of #276). An operator's reset ends the sessions of an account by raising its sign-in epoch
 * (SignOutLockedAccount reads it at the start of each request), and it holds the account row until it commits. A request
 * that passed that check just before the reset and writes afterwards waits on the row, and would then store its access
 * (a passkey, a secret, a link, a token, an address, new codes, a password) for a session that no longer exists. With
 * this step it reads the epoch under the row and is ended instead.
 *
 * Call it inside the transaction of the write, before the write. It does nothing for a request that is not the
 * sign-in of $user (a queue, the console, an operator acting on another account, the redemption of an invitation, whose
 * account is not signed in yet): the redemption is exempt on purpose, nobody holds a session there.
 *
 * A test (tests/Feature/Security/LiveSessionUseTest.php) keeps the known ways on this step and lists what is exempt.
 */
final class LiveSession
{
    /** @throws AuthenticationException when the session of this request ended with a reset */
    public static function lockAccount(?User $user): void
    {
        if ($user === null) {
            return;
        }

        DB::table('users')->where('id', $user->getKey())->lockForUpdate()->value('id');
        self::assertCurrent($user);
    }

    /**
     * For a row that is locked already (RoleGuard::lockAccounts, shared is enough): a lock or reset that committed
     * before is seen here, a later one waits for this change and then contains what it issued (ADR-0030).
     *
     * @throws AuthenticationException when the session of this request ended with a reset
     */
    public static function assertCurrent(User $user): void
    {
        $request = app('request');
        // The session first: a request without one (a token, the console) has no sign-in to end, and asking it for its
        // user would resolve the guard for nothing.
        if (! $request->hasSession()) {
            return;
        }
        $current = $request->user();
        if ($current instanceof User && $current->is($user) && SignInEpoch::outdated($request->session(), $user)) {
            throw new AuthenticationException('The session ended with a reset of the account.');
        }
    }
}
