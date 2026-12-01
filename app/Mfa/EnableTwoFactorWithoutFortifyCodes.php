<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Fortify;

/**
 * Fortify's "enable TOTP", without Fortify's recovery codes (task 12): it
 * writes a new secret and nothing into `two_factor_recovery_codes`; the codes
 * are our own (RecoveryCodes) and are made once the app is confirmed.
 *
 * Setting the app up anew ("Neu einrichten", `force`) also takes the
 * confirmation away: until the first code of the new secret is confirmed the
 * account has no authenticator app, and a code of the old secret does not
 * count either (Fortify keeps `two_factor_confirmed_at`, so the new,
 * unconfirmed secret would count at once).
 */
final class EnableTwoFactorWithoutFortifyCodes extends EnableTwoFactorAuthentication
{
    public function __invoke($user, $force = false)
    {
        if (empty($user->two_factor_secret) || $force === true) {
            $user->forceFill([
                'two_factor_secret' => Fortify::currentEncrypter()->encrypt($this->provider->generateSecretKey()),
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();

            TwoFactorAuthenticationEnabled::dispatch($user);
        }
    }
}
