<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Audit\AuditEntry;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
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

    /** Longer than any request that ran beside the change can take, on top of the lifetime of a session. */
    private const KEPT_SLACK_SECONDS = 300;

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

    /**
     * This session goes on after its own change raised the number, under the same id. A request of the session that
     * runs beside the change still holds the old number, and saves it over the new one when it ends. The browser may
     * stay idle after that for as long as the session lives, so the number is noted under the session id for that
     * long too, and outdated() takes it from there.
     *
     * Called inside the transaction of the change, before the commit, so that no request can see the new number
     * without the note. The note holds only while $change, an entry of the audit log written in the same transaction,
     * exists: a change that is rolled back leaves a note that nothing honours, whatever the cache is. Its number
     * would come again with the next raise, and this session would live on past it. The session takes the number
     * once the change is committed.
     */
    public static function keep(Session $session, User $user, AuditEntry $change): void
    {
        Cache::put(self::keptKey($session), ['epoch' => (int) ($user->getAttributes()['sign_in_epoch'] ?? 0), 'change' => (int) $change->getKey()],
            Config::integer('session.lifetime') * 60 + self::KEPT_SLACK_SECONDS);
        DB::afterCommit(fn () => self::remember($session, $user));
    }

    public static function outdated(Session $session, User $user): bool
    {
        $stored = $session->get(self::SESSION_KEY, 0);
        $current = self::current($user);
        if ((is_int($stored) ? $stored : 0) === $current) {
            return false;
        }
        // Kept for exactly this number: any change after it ends the session as usual.
        $kept = Cache::get(self::keptKey($session));
        if (! is_array($kept) || ($kept['epoch'] ?? null) !== $current || ! AuditEntry::query()->whereKey($kept['change'] ?? 0)->exists()) {
            return true;
        }
        $session->put(self::SESSION_KEY, $current);

        return false;
    }

    /** The id is the secret of the session: only its hash is used as a key. */
    private static function keptKey(Session $session): string
    {
        return 'auth.kept_session.'.hash('sha256', $session->getId());
    }

    /** Read from the database, not from the account the guard holds. */
    private static function current(User $user): int
    {
        return (int) DB::table('users')->where('id', $user->getKey())->value('sign_in_epoch');
    }
}
