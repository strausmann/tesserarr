<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Identity\HostSessionGuard;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;

/**
 * Fortify's "disable TOTP" through TotpSecrets::revoke(): the confirmed
 * secret and a pending one go together (task 12). What is removed is decided on the locked row (#210, S1), and the
 * removal and its follow-up work (audit entry, recovery codes: SecondFactorEvents::totpRemoved) share a transaction.
 */
final class DisableTwoFactorWithPendingSecret extends DisableTwoFactorAuthentication
{
    public function __invoke($user)
    {
        DB::transaction(function () use ($user): void {
            LiveSession::lockActor();
            // A set-up that is only cancelled takes no factor away.
            $app = User::query()->whereKey($user->getKey())->whereNotNull('two_factor_confirmed_at')->exists();
            if (TotpSecrets::clear($user)) {
                TwoFactorAuthenticationDisabled::dispatch($user);
                if ($app) {
                    HostSessionGuard::replaceRememberOf(Auth::guard('web'), $user);
                }
            }
        });
    }
}
