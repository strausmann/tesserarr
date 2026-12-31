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
 *
 * Every start makes a new secret, and it is shown and confirmed only in the
 * session that started it: a secret somebody else read is never reused.
 */
final class EnableTwoFactorWithoutFortifyCodes extends EnableTwoFactorAuthentication
{
    /** Session key: the hash of the stored secret this session began to set up. */
    public const BEGUN = 'mfa.totp_setup';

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
                $this->begun($user, $secret);
            }

            return;
        }

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_pending_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
        $this->begun($user, $secret);
    }

    private function begun(mixed $user, string $secret): void
    {
        session()->put(self::BEGUN, hash('sha256', $secret));
        TwoFactorAuthenticationEnabled::dispatch($user);
    }

    /**
     * The secret this session is setting up: the pending one, else an
     * unconfirmed one; null when this session began none that still stands.
     */
    public static function setupSecret(object $user): ?string
    {
        $pending = $user->two_factor_pending_secret ?? null;
        $first = ($user->two_factor_confirmed_at ?? null) === null ? $user->two_factor_secret ?? null : null;
        $secret = is_string($pending) ? $pending : $first;

        return is_string($secret) && session()->get(self::BEGUN) === hash('sha256', $secret) ? $secret : null;
    }
}
