<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Fortify;

/**
 * Confirms the secret being set up with its first code (task 12, review
 * round 1, I1): the pending secret of a new app replaces the confirmed one
 * in one write, a first app becomes confirmed. A wrong code changes nothing,
 * so the old app keeps working. The secret is read under the account row: a reset that committed since the model was
 * loaded must not be undone by confirming the secret it removed (#210, S1).
 */
final class ConfirmTwoFactorWithPendingSecret extends ConfirmTwoFactorAuthentication
{
    public function __invoke($user, $code)
    {
        DB::transaction(function () use ($user, $code): void {
            DB::table('users')->where('id', $user->getKey())->lockForUpdate()->value('id');
            $user->refresh();
            // A session from before an operator reset (the sign-in epoch went up) must not finish a set-up it began (S2).
            $request = app('request');
            if ($user instanceof User && $request->hasSession() && SignInEpoch::outdated($request->session(), $user)) {
                throw ValidationException::withMessages([
                    'code' => [__('The provided two factor authentication code was invalid.')],
                ])->errorBag('confirmTwoFactorAuthentication');
            }
            $secret = EnableTwoFactorWithoutFortifyCodes::setupSecret($user);
            if ($secret === null || empty($code) || ! $this->provider->verify(Fortify::currentEncrypter()->decrypt($secret), (string) $code)) {
                throw ValidationException::withMessages([
                    'code' => [__('The provided two factor authentication code was invalid.')],
                ])->errorBag('confirmTwoFactorAuthentication');
            }

            $user->forceFill([
                'two_factor_secret' => $secret,
                'two_factor_pending_secret' => null,
                'two_factor_confirmed_at' => now(),
            ])->save();
        });

        TwoFactorAuthenticationConfirmed::dispatch($user);
    }
}
