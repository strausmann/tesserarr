<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use App\Satellites\Satellite;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * "Lock the account row, then check the sign-in": the one step of every write a signed-in actor makes (S1/S2/I3 of the
 * review of #276, ADR-0030). A lock or a recovery of an account raises its sign-in epoch, revokes its tokens and holds
 * the account row until it commits. A request that passed the checks at its start just before and writes afterwards
 * waits on the row, and would then store its change for a sign-in that no longer exists. With this step it reads the
 * state under the row and is ended instead.
 *
 * The actor is whoever signs the request: a session, a personal access token or the token of a satellite. A request
 * nobody signed (a queue job, the console, the redemption of an invitation, a sign-in) passes.
 *
 * - write() runs a change in a transaction that starts with this step; lockActor() is the step itself, for a change
 *   that has a transaction already. Ask the network first and open the transaction afterwards.
 * - lockAccount() is the same for one named account that is the actor's own.
 * - assertCurrent() is for a row that is locked already (RoleGuard::lockAccounts, which takes account rows in id order:
 *   never call lockActor() before it in the same transaction).
 *
 * A test (tests/Feature/Security/RouteInventoryTest.php) takes every route that changes something from the route
 * registration and fails for one that neither does this step nor is listed there with a reason.
 */
final class LiveSession
{
    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @param  int<1, max>  $attempts
     * @return T
     *
     * @throws AuthenticationException when the sign-in of the actor ended
     */
    public static function write(Closure $write, int $attempts = 3): mixed
    {
        return DB::transaction(function () use ($write) {
            self::lockActor();

            return $write();
        }, $attempts);
    }

    /**
     * Inside a transaction, before the change.
     *
     * @throws AuthenticationException when the sign-in of the actor ended
     */
    public static function lockActor(): void
    {
        $actor = self::actor();
        if ($actor instanceof User) {
            // No key update: it holds off a lock or recovery (an update of the row) and still lets rows that name
            // the account be written.
            DB::table('users')->where('id', $actor->getKey())->lock('for no key update')->value('id');
            self::assertCurrent($actor);
        } elseif ($actor instanceof Satellite) {
            self::assertRegistered($actor);
        }
    }

    /** @throws AuthenticationException when the sign-in of this request ended with a lock or a reset */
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
     * @throws AuthenticationException when the sign-in of this request ended with a lock or a reset
     */
    public static function assertCurrent(User $user): void
    {
        $request = app('request');
        $current = self::actor();
        if (! $current instanceof User || ! $current->is($user)) {
            return;
        }

        $row = DB::table('users')->where('id', $user->getKey())->first(['locked_at']);
        if ($row === null || $row->locked_at !== null) {
            throw new AuthenticationException('The account is locked or gone.');
        }
        if ($request->hasSession() && SignInEpoch::outdated($request->session(), $user)) {
            throw new AuthenticationException('The session ended with a reset of the account.');
        }
        /** @var mixed $token null or a transient token for a session, whatever the annotation of Sanctum says */
        $token = $current->currentAccessToken();
        if ($token instanceof PersonalAccessToken && ! self::tokenStands($token)) {
            throw new AuthenticationException('The token was revoked.');
        }
    }

    /** The account the request is signed in as, or null: to take its row together with others, in id order. */
    public static function signedInAccount(): ?User
    {
        $actor = self::actor();

        return $actor instanceof User ? $actor : null;
    }

    /**
     * Who the request is signed in as, only when a guard has authenticated it already: asking for the user would
     * otherwise resolve a guard for nothing (a queue, the console, a route without a sign-in), and keep it.
     */
    private static function actor(): mixed
    {
        // Without a resolved guard nobody has been authenticated; resolving one here would also build the session
        // store from the configuration of this moment (tests/Feature/Privacy/SessionPrivacyTest.php).
        return Auth::hasResolvedGuards() && Auth::hasUser() ? Auth::user() : null;
    }

    /** The order of a revocation: the satellite's row, then its token (SatelliteRegistrar::revoke). */
    private static function assertRegistered(Satellite $satellite): void
    {
        $row = DB::table('satellites')->where('id', $satellite->getKey())->lock('for no key update')->first(['revoked_at']);
        /** @var mixed $token see assertCurrent() */
        $token = $satellite->currentAccessToken();
        if ($row === null || $row->revoked_at !== null || ($token instanceof PersonalAccessToken && ! self::tokenStands($token))) {
            throw new AuthenticationException('The satellite was revoked.');
        }
    }

    private static function tokenStands(PersonalAccessToken $token): bool
    {
        return DB::table('personal_access_tokens')->where('id', $token->getKey())->sharedLock()->value('id') !== null;
    }
}
