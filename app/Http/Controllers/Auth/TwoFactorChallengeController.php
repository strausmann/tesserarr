<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Identity\LoginMethod;
use App\Identity\SignInGate;
use App\Identity\SignInRefused;
use App\Identity\SignInWay;
use App\Mfa\RecoveryCodes;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * The answer to the TOTP challenge of the password sign-in (task 12): in
 * place of Fortify's TwoFactorAuthenticatedSessionController::store, which
 * checks a recovery code against Fortify's own, encrypted codes. Here a
 * recovery code is checked against RecoveryCodes (used up, logged), a TOTP
 * code against Fortify's provider (a code counts once per time window).
 * On success the session records the second factor (SessionAuthContext), so
 * EnsureMfaSatisfied lets the account through.
 */
final class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private readonly SignInGate $gate,
        private readonly RecoveryCodes $codes,
    ) {}

    public function __invoke(TwoFactorLoginRequest $request): mixed
    {
        $user = $request->challengedUser();
        if (! $user instanceof User) {
            return app(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }

        // A new password, a lock or a recovery since the password was checked: start again.
        $epoch = $request->session()->get('login.epoch');
        if ($epoch !== (int) ($user->getAttributes()['sign_in_epoch'] ?? 0)) {
            $request->session()->forget(['login.id', 'login.remember', 'login.epoch']);

            return app(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }

        $recovery = (string) $request->input('recovery_code', '');
        $passed = $recovery !== ''
            ? $this->codes->consume($user, $recovery)
            : $request->hasValidCode();
        if (! $passed) {
            event(new TwoFactorAuthenticationFailed($user));

            return app(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }
        $request->session()->forget(['login.id', 'login.epoch']);

        event(new ValidTwoFactorAuthenticationCodeProvided($user));
        try {
            $this->gate->enter($user, SignInWay::password($user, $epoch), $request->remember());
        } catch (SignInRefused) {
            $request->session()->forget('login.remember');

            return app(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }
        $request->session()->regenerate();
        SessionAuthContext::proveSecondFactor($request->session(), $user, LoginMethod::Password);

        return app(TwoFactorLoginResponse::class)->toResponse($request);
    }
}
