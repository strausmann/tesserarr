<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Concurrency\ConcurrencyBarrier;
use App\Identity\DisabledSignIns;
use App\Identity\Identity;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds a signed-in account that needs a second factor, or has one of its own
 * (MfaPolicy::requiredInSession), and whose session has proven none at the
 * door (Spec 9.3, ADR-0029): every session route answers with the way to one,
 * except the routes of that way and the pages whose proof is the token of
 * their own link (PROVED_BY_TOKEN).
 *
 * - The account has no second factor yet: to `mfa.enroll` (set up a passkey
 *   or the authenticator app; ENROLMENT lists what that needs).
 * - It has one, but did not use it in this session: to `mfa.challenge`
 *   (CHALLENGE).
 *
 * A request that wants JSON (the session API) gets 403 `mfa_required` with
 * the next step instead, and so does an Inertia form or partial reload: the
 * open page keeps what was typed and says what is missing, and `background`
 * tells it whether nobody pressed anything (a reload or the channel
 * authorisation), which it announces only once. Signing out always works.
 *
 * A session of an auto-linked identity whose account has no second factor
 * (any more) is signed out instead of sent to set one up (task review I1).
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

    /**
     * Pages whose proof is the token in the fragment of their link, open to a session that has not proven its
     * factor: the door would drop the fragment on the way, and they give nothing a guest does not get.
     */
    public const PROVED_BY_TOKEN = [
        'email.confirm.show',
        'email.confirm',
        'invite.show',
        'invite.check',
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

    public function __construct(
        private readonly MfaPolicy $policy,
        private readonly DisabledSignIns $disabled,
        private readonly ConcurrencyBarrier $barrier,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }
        $this->barrier->reached('mfa.door');
        $context = SessionAuthContext::of($request->session(), $user);
        if (! $this->policy->requiredInSession($user, $context)) {
            $this->disabled->proved($user, $context, $request->session());

            return $next($request);
        }
        if ($this->policy->isSatisfied($user, $context)) {
            if ($context?->pendingIdentityId !== null) {
                // The own factor followed the auto-link: later sign-ins through
                // the identity count by the provider's trust setting again (task 13).
                $pending = $context->pendingIdentityId;
                // It loosens what a later sign-in asks for: only for a sign-in that still stands.
                LiveSession::write(fn () => Identity::query()->whereKey($pending)->where('user_id', $user->getKey())->update(['requires_own_factor' => false]));
                $context->withoutPendingIdentity()->store($request->session());
            }
            // A new way that had to prove the factor has done so: the older ones are switched off now (ADR-0037).
            $this->disabled->proved($user, $context, $request->session());

            return $next($request);
        }

        $enrol = ! $this->policy->hasSecondFactor($user);
        if ($enrol && $context?->pendingIdentityId === null) {
            // No factor is left to prove: the new way of a waiting recovery takes over at once (ADR-0037).
            $this->disabled->proved($user, $context, $request->session());
        }
        if ($enrol && $context?->pendingIdentityId !== null) {
            // Signed in through an auto-linked identity that waits for the own
            // factor, and the account lost it meanwhile (task review I1): the
            // identity alone never sets up a new one. Signed out, as
            // OidcSignIn refuses such a sign-in from now on.
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['error' => 'signed_out'], 401)
                : redirect()->route('login');
        }
        $route = (string) $request->route()?->getName();
        if (in_array($route, [...($enrol ? self::ENROLMENT : self::CHALLENGE), ...self::PROVED_BY_TOKEN], true)) {
            return $next($request);
        }

        $next = $enrol ? 'mfa.enroll' : 'mfa.challenge';
        $inertia = $request->header('X-Inertia') !== null;
        $onOpenPage = $inertia && (! $request->isMethod('GET') || $request->header('X-Inertia-Partial-Component') !== null);
        if ($onOpenPage || ($request->expectsJson() && ! $inertia)) {
            return response()->json([
                'error' => 'mfa_required',
                'next' => $enrol ? 'enroll' : 'challenge',
                'background' => $request->isMethod('GET') || $request->is('broadcasting/auth'),
                'message' => __('mfa.required'),
            ], 403);
        }

        // A page asked for comes back after the factor (url.intended); a form post does not.
        return $request->isMethod('GET') ? redirect()->guest(route($next)) : redirect()->route($next);
    }
}
