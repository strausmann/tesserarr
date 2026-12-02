<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;

/**
 * Fortify's "disable TOTP" through TotpSecrets::revoke(): the confirmed
 * secret and a pending one go together (task 12).
 */
final class DisableTwoFactorWithPendingSecret extends DisableTwoFactorAuthentication
{
    public function __invoke($user)
    {
        $any = $user->two_factor_secret !== null || $user->two_factor_pending_secret !== null || $user->two_factor_confirmed_at !== null;
        TotpSecrets::revoke($user);
        if ($any) {
            TwoFactorAuthenticationDisabled::dispatch($user);
        }
    }
}
