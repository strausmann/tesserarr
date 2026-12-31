<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController as VendorPasskeyLoginController;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Passkeys;

/** The package's passkey sign-in, signing in through SignInGate instead of the guard (routes/fortify.php). */
final class PasskeyLoginController extends VendorPasskeyLoginController
{
    public function store(PasskeyVerificationRequest $request, VerifyPasskey $verify): PasskeyLoginResponse
    {
        $passkey = $verify($request->credential(), $request->verificationOptions());
        $user = $passkey->user;
        if (! $user instanceof User || ! Passkeys::allowsLogin($request, $passkey)) {
            throw InvalidPasskeyException::make(__('Unable to sign in with this account.'));
        }
        try {
            app(SignInGate::class)->enter($user, SignInWay::passkey($user, (int) $passkey->getKey()), $request->remember());
        } catch (SignInRefused $refused) {
            if ($refused->reason === SignInRefused::DISABLED) {
                throw ValidationException::withMessages(['credential' => __('auth.way_disabled')]);
            }
            throw InvalidPasskeyException::make(__('Unable to sign in with this account.'));
        }
        $request->session()->regenerate();

        return app(PasskeyLoginResponse::class);
    }
}
