<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Fortify;

/**
 * Fortify's "enable TOTP", without Fortify's recovery codes (task 12): it
 * writes a new secret and nothing into `two_factor_recovery_codes`; the codes
 * are our own (RecoveryCodes) and are made once an app is confirmed.
 *
 * Setting a confirmed app up anew ("Neu einrichten", `force`) keeps the
 * confirmed app: the new secret waits in `two_factor_pending_secret` and
 * replaces the old one only when its first code is confirmed
 * (ConfirmTwoFactorWithPendingSecret). An abandoned set-up therefore never
 * takes the account's factor away (review round 1, I1); a secret nobody
 * confirmed never counts.
 */
final class EnableTwoFactorWithoutFortifyCodes extends EnableTwoFactorAuthentication
{
    public function __invoke($user, $force = false)
    {
        // Under the account row, and only for a session a reset has not ended (S1/I3): the secret written here is read
        // from the row, not from the model loaded before the lock.
        DB::transaction(function () use ($user, $force): void {
            LiveSession::lockAccount($user instanceof User ? $user : null);
            $user->refresh();
            $this->start($user, $force);
        });
    }

    private function start(mixed $user, mixed $force): void
    {
        $secret = Fortify::currentEncrypter()->encrypt($this->provider->generateSecretKey());
        if ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
            if ($force === true) {
                $user->forceFill(['two_factor_pending_secret' => $secret])->save();
                TwoFactorAuthenticationEnabled::dispatch($user);
            }

            return;
        }

        if (empty($user->two_factor_secret) || $force === true) {
            $user->forceFill([
                'two_factor_secret' => $secret,
                'two_factor_pending_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();

            TwoFactorAuthenticationEnabled::dispatch($user);
        }
    }

    /** The secret the person is setting up: the pending one, else an unconfirmed one; null when none is being set up. */
    public static function setupSecret(object $user): ?string
    {
        $pending = $user->two_factor_pending_secret ?? null;
        if (is_string($pending)) {
            return $pending;
        }

        return ($user->two_factor_confirmed_at ?? null) === null && is_string($user->two_factor_secret ?? null) ? $user->two_factor_secret : null;
    }
}
