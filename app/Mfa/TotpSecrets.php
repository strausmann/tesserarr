<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;

/**
 * The one way to take the authenticator app of an account away (task 12):
 * the confirmed secret, a secret still waiting to be confirmed and Fortify's
 * old codes go together. Every path that revokes the app uses it (the own
 * removal, DisableTwoFactorWithPendingSecret; the operator's reset,
 * FactorReset), so a pending secret of an abandoned set-up never outlives a
 * reset and can be confirmed later (security review, MEDIUM).
 *
 * A pending secret is never a factor (MfaPolicy::hasSecondFactor reads only
 * the confirmed one).
 */
final class TotpSecrets
{
    /** Revokes the app of $user; true when it had a confirmed one. */
    public static function revoke(User $user): bool
    {
        $had = $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null;
        if ($user->two_factor_secret !== null || $user->two_factor_pending_secret !== null
            || $user->two_factor_recovery_codes !== null || $user->two_factor_confirmed_at !== null) {
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_pending_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();
        }

        return $had;
    }

    /** Drops only a secret waiting to be confirmed (the confirmed app stays). */
    public static function dropPending(User $user): void
    {
        if ($user->two_factor_pending_secret !== null) {
            $user->forceFill(['two_factor_pending_secret' => null])->save();
        }
    }
}
