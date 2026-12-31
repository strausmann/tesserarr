<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Identity\LoginMethod;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;

/**
 * What the sign-in and the own second factors change (task 12), registered
 * in AppServiceProvider:
 *
 * - Every sign-in starts a new SessionAuthContext: a passkey sign-in (the
 *   assertion verified in this request) counts as a second factor (UV), any
 *   other as the password alone. The TOTP challenge, the redemption and the
 *   upstream sign-ins add what they proved afterwards.
 * - Setting up a factor in a session proves it in that session (a TOTP code
 *   of the new secret was just checked, a passkey was just made with user
 *   verification); the first factor of an account comes with a set of
 *   recovery codes, shown once (RecoveryCodeView).
 * - Removing the last second factor deletes the recovery codes.
 * - Each change is logged (Spec 12.10).
 *
 * Request state only through the request object of the event's request.
 */
final class SecondFactorEvents
{
    /** Request attribute: the account whose passkey assertion this request verified. */
    public const PASSKEY_VERIFIED = 'tesserarr.mfa.passkey_verified';

    /** Request attribute: the id of that passkey. */
    private const PASSKEY_ID = 'tesserarr.mfa.passkey_id';

    public function __construct(
        private readonly RecoveryCodes $codes,
        private readonly MfaPolicy $policy,
        private readonly AuditLogger $audit,
        private readonly Request $request,
        private readonly SignInReview $review,
    ) {}

    public function passkeyVerified(PasskeyVerified $event): void
    {
        $this->request->attributes->set(self::PASSKEY_VERIFIED, $event->user->getAuthIdentifier());
        $this->request->attributes->set(self::PASSKEY_ID, (int) $event->passkey->getKey());
    }

    public function signedIn(Login $event): void
    {
        $user = $event->user;
        if (! $user instanceof User || ! $this->request->hasSession()) {
            return;
        }
        $passkey = $this->request->attributes->get(self::PASSKEY_VERIFIED) === $user->getKey();
        $context = $passkey
            ? SessionAuthContext::passkey($user, $this->request->attributes->get(self::PASSKEY_ID))
            // "Remember me" signs in with nothing the person has at hand.
            : SessionAuthContext::password($user, Auth::guard('web')->viaRemember());
        $context->store($this->request->session());
        // The session belongs to the account's current sign-in epoch (operator reset ends older ones).
        SignInEpoch::remember($this->request->session(), $user);
        if ($event->remember) {
            SignInEpoch::withdrawStaleRemember($user);
        }
    }

    /** The password was right and the code is asked for: what waits for it ends with the account's sessions. */
    public function challenged(TwoFactorAuthenticationChallenged $event): void
    {
        if ($this->request->hasSession()) {
            $this->request->session()->put('login.epoch', (int) ($event->user->getAttributes()['sign_in_epoch'] ?? 0));
        }
    }

    public function totpSetupStarted(TwoFactorAuthenticationEnabled $event): void
    {
        // A new secret, not active until its first code is confirmed.
        $this->audit->record(AuditAction::TotpSetupStarted, Actor::user($event->user), $event->user);
    }

    public function totpConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        $user = $event->user;
        $this->audit->record(AuditAction::TotpEnabled, Actor::user($user), $user);
        $this->firstFactorSetUp($user, 'totp', 'totp', LoginMethod::Password);
    }

    public function passkeyRegistered(PasskeyRegistered $event): void
    {
        $user = $event->user;
        if (! $user instanceof User) {
            return;
        }
        // The id only, never the name a person gave it.
        $this->audit->record(AuditAction::PasskeyAdded, Actor::user($user), $user, ['passkey' => (int) $event->passkey->getKey()]);
        $this->firstFactorSetUp($user, 'passkey', (string) $event->passkey->getKey(), LoginMethod::Passkey);
    }

    public function totpRemoved(TwoFactorAuthenticationDisabled $event): void
    {
        $this->audit->record(AuditAction::TotpRemoved, Actor::user($event->user), $event->user);
        $this->renewSession($event->user);
        $this->forgetCodesWithoutFactor($event->user);
    }

    public function passkeyDeleted(PasskeyDeleted $event): void
    {
        $user = $event->user;
        if ($user instanceof User) {
            $this->audit->record(AuditAction::PasskeyRemoved, Actor::user($user), $user, ['passkey' => (int) $event->passkey->getKey()]);
            $this->renewSession($user);
            $this->forgetCodesWithoutFactor($user);
        }
    }

    private function firstFactorSetUp(User $user, string $factor, string $ref, LoginMethod $fallback): void
    {
        // Only in the session of the account itself: a passkey made while
        // redeeming an invitation belongs to an account that is not signed in
        // yet; its codes are made from "My account", where they can be shown.
        if (! $this->request->hasSession() || ! $this->request->user() instanceof User || ! $this->request->user()->is($user)) {
            return;
        }
        // While a recovery is being looked at, a factor set up by the session that may answer counts as its own.
        $this->review->adopt($user, $this->request->session(), $factor, $ref);
        // A new id: a copy of the cookie from before does not get the factor with it.
        $this->request->session()->migrate(true);
        SessionAuthContext::proveSecondFactor($this->request->session(), $user, $fallback);
        if (! $this->codes->exists($user)) {
            RecoveryCodeView::offer($this->request->session(), $this->codes->regenerate($user, $factor, $ref));
            $this->review->adopt($user, $this->request->session(), 'codes');
        }
    }

    /** The session of the account itself gets a new id when what proves it changes. */
    private function renewSession(User $user): void
    {
        if ($this->request->hasSession() && $this->request->user() instanceof User && $this->request->user()->is($user)) {
            $this->request->session()->migrate(true);
        }
    }

    private function forgetCodesWithoutFactor(User $user): void
    {
        if (! $this->policy->hasSecondFactor($user->refresh())) {
            $this->codes->forget($user);
        }
    }
}
