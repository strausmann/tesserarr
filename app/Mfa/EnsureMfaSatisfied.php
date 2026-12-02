<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Identity\Identity;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds a signed-in account that needs a second factor (MfaPolicy) and whose
 * session has none at the door (Spec 9.3): every session route answers with
 * the way to one, except the routes of that way.
 *
 * - The account has no second factor yet: to `mfa.enroll` (set up a passkey
 *   or the authenticator app; ENROLMENT lists what that needs).
 * - It has one, but did not use it in this session: to `mfa.challenge`
 *   (CHALLENGE).
 *
 * A request that wants JSON (the session API) gets 403 `mfa_required` with
 * the next step instead. Signing out always works.
 */
final class EnsureMfaSatisfied
{
    /** Route names an account without any second factor may use: setting one up, signing out. */
    public const ENROLMENT = [
        'mfa.enroll',
        'logout',
        'language.update',
        // The password, or a fresh upstream sign-in of an account without one
        // (task 13), confirms setting up the first factor (ConfirmationProofs::kindsFor).
        'confirmation.show',
        'confirmation.password',
        'confirmation.upstream',
        'two-factor.enable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.confirm',
        'passkey.registration-options',
        'passkey.store',
        // The new recovery codes, shown once right after the first factor.
        'account.recovery-codes',
        'account.recovery-codes.fresh',
    ];

    /** Route names an account with a second factor may use before it proved it in this session. */
    public const CHALLENGE = [
        'mfa.challenge',
        'mfa.challenge.passkey-options',
        'mfa.challenge.passkey',
        'mfa.challenge.totp',
        'mfa.challenge.recovery',
        'logout',
        'language.update',
    ];

    public function __construct(private readonly MfaPolicy $policy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }
        $context = SessionAuthContext::of($request->session(), $user);
        if (! $this->policy->requiredInSession($user, $context)) {
            return $next($request);
        }
        if ($this->policy->isSatisfied($user, $context)) {
            if ($context?->pendingIdentityId !== null) {
                // The own factor followed the auto-link: later sign-ins through
                // the identity count by the provider's trust setting again (task 13).
                Identity::query()->whereKey($context->pendingIdentityId)->where('user_id', $user->getKey())->update(['requires_own_factor' => false]);
                $context->withoutPendingIdentity()->store($request->session());
            }

            return $next($request);
        }

        $enrol = ! $this->policy->hasSecondFactor($user);
        $route = (string) $request->route()?->getName();
        if (in_array($route, $enrol ? self::ENROLMENT : self::CHALLENGE, true)) {
            return $next($request);
        }

        $next = $enrol ? 'mfa.enroll' : 'mfa.challenge';
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['error' => 'mfa_required', 'next' => $enrol ? 'enroll' : 'challenge', 'message' => __('mfa.required')], 403);
        }

        // A page asked for comes back after the factor (url.intended); a form post does not.
        return $request->isMethod('GET') ? redirect()->guest(route($next)) : redirect()->route($next);
    }
}
