<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Mfa;

use App\Http\Controllers\Controller;
use App\Http\SelfService;
use App\Identity\LoginMethod;
use App\Mfa\ConfirmationProofs;
use App\Mfa\MfaPolicy;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The two doors of EnsureMfaSatisfied (task 12, Spec 9.3), for a signed-in
 * account that needs a second factor:
 *
 * - enroll: it has none yet. The page offers a passkey and the
 *   authenticator app; both are set up through their usual routes, confirmed
 *   with the password (the one change the password may confirm,
 *   ConfirmationProofs::kindsFor). Setting one up proves it in this session.
 * - challenge: it has one but did not use it in this session (a password
 *   sign-in of an account with a passkey, a "remember me" sign-in, an
 *   upstream sign-in that is not trusted). A passkey of this account (user
 *   verification), a TOTP code or a recovery code proves it.
 *
 * Self-service: it proves who one is and changes nothing but the session
 * (a recovery code is used up and logged by RecoveryCodes).
 */
#[SelfService]
final class MfaController extends Controller
{
    private const PASSKEY_OPTIONS = 'mfa.challenge.passkey_options';

    public function __construct(
        private readonly MfaPolicy $policy,
        private readonly RecoveryCodes $codes,
        private readonly ConfirmationProofs $proofs,
    ) {}

    public function enroll(Request $request, #[CurrentUser] User $user): Response|RedirectResponse
    {
        if ($this->policy->hasSecondFactor($user) || ! $this->policy->requiredFor($user)) {
            return redirect()->route('account');
        }

        return Inertia::render('auth/MfaEnroll', [
            // Why: the switch for everybody, or the permissions of the account.
            'reason' => $this->policy->requiredForEverybody() ? 'everybody' : 'administrative',
            'has_password' => $user->password !== null,
            // Whether the set-up can be confirmed now: the password, or for an
            // account without one a fresh OIDC sign-in of this session (task 13).
            'can_confirm' => $this->proofs->kindsFor($user, SecurityAction::SetupTotp, $request->session()) !== [],
            // How this session signed in: behind a header proxy nothing confirms the set-up (task 15), and the page says what to do.
            'signed_in_via' => SessionAuthContext::of($request->session(), $user)?->method->value,
        ]);
    }

    public function challenge(Request $request, #[CurrentUser] User $user): Response|RedirectResponse
    {
        if ($this->satisfied($request, $user)) {
            return redirect()->intended(route('home'));
        }

        return Inertia::render('auth/MfaChallenge', [
            'mode' => 'session',
            'ways' => $this->ways($user),
        ]);
    }

    public function passkeyOptions(Request $request, #[CurrentUser] User $user, GenerateVerificationOptions $generate): JsonResponse
    {
        abort_unless(in_array('passkey', $this->ways($user), true), 403);
        // Only the passkeys of this account (allowCredentials), user verification required.
        $options = $generate($user);
        $request->session()->put(self::PASSKEY_OPTIONS, WebAuthn::toJson($options));

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function passkey(Request $request, #[CurrentUser] User $user, VerifyPasskey $verify): JsonResponse
    {
        $request->validate(['credential' => ['required', 'array'], 'credential.type' => ['required', 'string', 'in:public-key']]);
        $serialized = $request->session()->pull(self::PASSKEY_OPTIONS);
        if (! is_string($serialized)) {
            throw ValidationException::withMessages(['credential' => __('confirmation.expired')]);
        }

        try {
            $credential = WebAuthn::fromJson((string) json_encode($request->input('credential')), PublicKeyCredential::class);
            $options = WebAuthn::fromJson($serialized, PublicKeyCredentialRequestOptions::class);
            // The account as third argument: a passkey of another account is refused.
            $verify($credential, $options, $user);
        } catch (Throwable) {
            throw ValidationException::withMessages(['credential' => __('confirmation.passkey_failed')]);
        }

        $this->proved($request, $user);

        return response()->json(['redirect' => redirect()->intended(route('home'))->getTargetUrl()]);
    }

    public function totp(Request $request, #[CurrentUser] User $user, TwoFactorAuthenticationProvider $provider): RedirectResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']])['code'];
        $secret = $user->two_factor_confirmed_at !== null ? $user->two_factor_secret : null;
        // Fortify's provider remembers a used code for its time window.
        if ($secret === null || ! $provider->verify((string) decrypt($secret), $code)) {
            throw ValidationException::withMessages(['code' => __('mfa.code_failed')]);
        }
        $this->proved($request, $user);

        return redirect()->intended(route('home'));
    }

    public function recovery(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $code = (string) $request->validate(['recovery_code' => ['required', 'string', 'max:32']])['recovery_code'];
        if (! $this->codes->consume($user, $code)) {
            throw ValidationException::withMessages(['recovery_code' => __('mfa.recovery_failed')]);
        }
        $this->proved($request, $user);

        return redirect()->intended(route('home'));
    }

    private function proved(Request $request, User $user): void
    {
        // A new session id for the session that now has its second factor.
        $request->session()->regenerate(true);
        SessionAuthContext::proveSecondFactor($request->session(), $user, LoginMethod::Password);
    }

    private function satisfied(Request $request, User $user): bool
    {
        $context = SessionAuthContext::of($request->session(), $user);

        return ! $this->policy->requiredInSession($user, $context) || $this->policy->isSatisfied($user, $context);
    }

    /** @return list<string> the ways $user has to prove a second factor */
    private function ways(User $user): array
    {
        $ways = [];
        if ($user->passkeys()->exists()) {
            $ways[] = 'passkey';
        }
        if ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
            $ways[] = 'totp';
        }
        if ($this->codes->remaining($user) > 0) {
            $ways[] = 'recovery';
        }

        return $ways;
    }
}
