<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/** Fortify's "disable TOTP", which also drops a secret still waiting to be confirmed (task 12). */
final class DisableTwoFactorWithPendingSecret extends DisableTwoFactorAuthentication
{
    public function __invoke($user)
    {
        if ($user->two_factor_pending_secret !== null) {
            $user->forceFill(['two_factor_pending_secret' => null])->save();
        }
        parent::__invoke($user);
    }
}
