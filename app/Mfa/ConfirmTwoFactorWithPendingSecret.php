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
 * so the old app keeps working. The secret is read under the account row, and a session a reset ended cannot confirm
 * (LiveSession): a reset that committed since the model was loaded is not undone by confirming the secret it removed.
 */
final class ConfirmTwoFactorWithPendingSecret extends ConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  mixed  $code  the request field as it came: Fortify's controller does not validate it
     */
    public function __invoke($user, $code)
    {
        DB::transaction(function () use ($user, $code): void {
            // The account row, then the epoch of the session (a reset that committed since must not be undone, S2).
            LiveSession::lockAccount($user instanceof User ? $user : null);
            $user->refresh();
            $secret = EnableTwoFactorWithoutFortifyCodes::setupSecret($user);
            $plain = $secret === null ? null : Fortify::currentEncrypter()->decrypt($secret);
            // Fortify's controller hands the field over unvalidated: a list is a wrong code.
            if ($plain === null || empty($code) || ! is_scalar($code) || ! $this->provider->verify($plain, (string) $code)) {
                throw ValidationException::withMessages([
                    'code' => [__('The provided two factor authentication code was invalid.')],
                ])->errorBag('confirmTwoFactorAuthentication');
            }

            $user->forceFill([
                // Encrypted again with the key of today: a set-up begun before a change of APP_KEY would otherwise stay
                // under the old key with a new confirmation date, and no query on the dates would find it.
                'two_factor_secret' => Fortify::currentEncrypter()->encrypt($plain),
                'two_factor_pending_secret' => null,
                'two_factor_confirmed_at' => now(),
            ])->save();
        });

        TwoFactorAuthenticationConfirmed::dispatch($user);
    }
}
