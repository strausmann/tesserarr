<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The one way to take the authenticator app of an account away (task 12):
 * the confirmed secret, a secret still waiting to be confirmed and Fortify's
 * old codes go together. Every path that revokes the app uses it (the own
 * removal, DisableTwoFactorWithPendingSecret; the operator's reset,
 * FactorReset), so a pending secret of an abandoned set-up never outlives a
 * reset and can be confirmed later (security review, MEDIUM).
 *
 * Both methods work on the row, not on the model in hand (#210): the row is
 * read FOR UPDATE and written with an UPDATE that does not ask what the model
 * thinks it holds. An Eloquent save writes only what the model sees as changed,
 * and "null to null" is no change; a model loaded before the owner's set-up
 * committed (route model binding runs before the lock of a reset) would leave
 * the secret standing. "A pending secret never outlives a revocation" must not
 * depend on how fresh the model is. The model is brought in line afterwards.
 *
 * A pending secret is never a factor (MfaPolicy::hasSecondFactor reads only
 * the confirmed one).
 */
final class TotpSecrets
{
    private const ALL = ['two_factor_secret', 'two_factor_pending_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];

    /** Revokes the app of $user; true when its row had a confirmed one. */
    public static function revoke(User $user): bool
    {
        return self::clearRow($user)['confirmed'];
    }

    /**
     * Clears the confirmed app and a pending secret of $user from the locked row; true when the row held anything of
     * either. What a caller does afterwards (event, audit, codes) follows this answer, never the loaded model.
     */
    public static function clear(User $user): bool
    {
        return self::clearRow($user)['any'];
    }

    /** @return array{confirmed: bool, any: bool} what the locked row held before it was cleared */
    private static function clearRow(User $user): array
    {
        $row = self::lockedRow($user);
        $held = $row !== null && array_filter($row, fn ($value) => $value !== null) !== [];
        $confirmed = $row !== null && $row['two_factor_secret'] !== null && $row['two_factor_confirmed_at'] !== null;
        $any = $row !== null && ($row['two_factor_secret'] !== null || $row['two_factor_pending_secret'] !== null || $row['two_factor_confirmed_at'] !== null);
        if ($held) {
            DB::table('users')->where('id', $user->getKey())->update(array_fill_keys(self::ALL, null));
        }
        self::line($user, self::ALL);

        return ['confirmed' => $confirmed, 'any' => $any];
    }

    /**
     * Drops a set-up that is not confirmed yet, in both forms it has: the pending secret of a new app next to a
     * confirmed one, and a first secret that waits in `two_factor_secret` with no confirmation (S2). A confirmed app stays.
     */
    public static function dropPending(User $user): void
    {
        $row = self::lockedRow($user);
        $columns = [];
        if ($row !== null && $row['two_factor_pending_secret'] !== null) {
            $columns[] = 'two_factor_pending_secret';
        }
        if ($row !== null && $row['two_factor_confirmed_at'] === null && ($row['two_factor_secret'] !== null || $row['two_factor_recovery_codes'] !== null)) {
            array_push($columns, 'two_factor_secret', 'two_factor_recovery_codes');
        }
        if ($columns !== []) {
            DB::table('users')->where('id', $user->getKey())->update(array_fill_keys($columns, null));
        }
        self::line($user, $columns === [] ? ['two_factor_pending_secret'] : $columns);
    }

    /**
     * The row of $user, locked until the end of the transaction (a lock in autocommit lasts the statement).
     *
     * @return array<string, mixed>|null
     */
    private static function lockedRow(User $user): ?array
    {
        $row = DB::table('users')->where('id', $user->getKey())->lockForUpdate()->first(self::ALL);

        return $row === null ? null : (array) $row;
    }

    /**
     * Brings the model in line with the row it just cleared, without a write of its own.
     *
     * @param  list<string>  $columns
     */
    private static function line(User $user, array $columns): void
    {
        $user->setRawAttributes(array_merge($user->getAttributes(), array_fill_keys($columns, null)), true);
    }
}
