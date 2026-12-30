<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Invitations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Invite\ReservationGate;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Identity\Oidc\OidcProvider;
use App\Identity\Oidc\OidcProviderRegistry;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Mfa\MfaEvidence;
use App\Mfa\MfaPolicy;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The page behind the link of an invitation (Invite-Phone.dc.html). Public:
 * the token is the proof. It travels in the fragment of the link
 * (/invite#<token>), which the browser never sends, so no access log,
 * referer or session (previous URL) sees it. The page posts it in the body
 * to see who invites and until when; nothing is used up here.
 *
 * The redemption itself belongs to the sign-in method the person chooses:
 * OIDC, Plex and the header (tasks 13 to 15) call InvitationService::redeem
 * with the identity they bring; password and passkey (task 11) reserve the
 * invitation here and complete it with FirstFactorController. Each of those
 * tasks adds its method to `methods`.
 */
final class RedeemController extends Controller
{
    public function __construct(
        private readonly InvitationService $invitations,
        private readonly LoginMethodSettings $loginMethods,
        private readonly ReservationGate $gate,
        private readonly OidcProviderRegistry $oidc,
        private readonly MfaPolicy $policy,
    ) {}

    public function show(): Response
    {
        return Inertia::render('auth/Redeem', ['invitation' => null, 'methods' => $this->methods(), 'oidc' => $this->oidc->buttons(), 'plex' => $this->loginMethods->enabled(LoginMethod::Plex), 'header' => $this->loginMethods->enabled(LoginMethod::Header), 'reservation' => null, 'owes' => null]);
    }

    /**
     * Holds the invitation for this session while the person chooses a
     * password or a passkey (task 11): RESERVATION_MINUTES, then it is free
     * again. Throttled to 5 an hour per address (route `throttle:invite-reserve`),
     * besides the 5 reservations an invitation allows.
     */
    public function reserve(Request $request): RedirectResponse
    {
        $valid = $request->validate(['token' => ['required', 'string', 'max:128']]);
        $invitation = $this->invitations->find((string) $valid['token']);
        if ($invitation === null || $invitation->kind === InvitationKind::Setup || $this->methods() === []) {
            return back()->withErrors(['token' => __('invitations.redeem.not_redeemable')]);
        }

        try {
            $reservation = $this->invitations->reserve((string) $valid['token'], (string) $request->ip());
        } catch (InvitationNotRedeemable) {
            return back()->withErrors(['token' => __('invitations.redeem.not_redeemable')]);
        }
        $reservation->store($request->session());

        // A page of its own (GET), so a refused first factor (redirect back)
        // and a reload come back to the step instead of a POST-only URL.
        return redirect()->route('invite.reserved', ['invitation' => $reservation->invitationId]);
    }

    /**
     * The first-factor step of a reservation this session holds. Without one
     * (another session, expired, used up) back to the start with one message.
     */
    public function reserved(Request $request, int $invitation): Response|RedirectResponse
    {
        try {
            $reservation = $this->gate->current($request, $invitation);
        } catch (HttpException) {
            return redirect()->route('invite.show')->withErrors(['token' => __('invitations.redeem.reservation_gone')]);
        }
        $model = Invitation::query()->findOrFail($reservation->invitationId);

        return Inertia::render('auth/Redeem', [
            ...$this->describe($model),
            'reservation' => ['invitation' => $reservation->invitationId, 'until' => $reservation->until->toIso8601String()],
            'owes' => null,
        ]);
    }

    /** What the invitation is, or one message for every reason it cannot be used. */
    public function check(Request $request): Response|RedirectResponse
    {
        $valid = $request->validate(['token' => ['required', 'string', 'max:128']]);
        $invitation = $this->invitations->find((string) $valid['token']);

        if ($invitation === null) {
            return back()->withErrors(['token' => __('invitations.redeem.not_redeemable')]);
        }

        if ($invitation->kind === InvitationKind::Setup) {
            // The setup code is entered on the setup page, not here.
            return back()->withErrors(['token' => __('invitations.redeem.not_redeemable')]);
        }

        return Inertia::render('auth/Redeem', [...$this->describe($invitation), 'reservation' => null, 'owes' => $this->owes($request)]);
    }

    /** @return array{invitation: array<string, mixed>, methods: list<string>, oidc: list<array{slug: string, name: string, logo: string|null}>, plex: bool, header: bool} */
    private function describe(Invitation $invitation): array
    {
        $by = $invitation->created_by_actor;
        $inviter = isset($by['id']) && in_array($by['type'], ['user', 'token'], true)
            ? User::query()->find($by['id'])?->shownName()
            : null;

        $account = $invitation->kind === InvitationKind::Recovery ? $invitation->forUser : null;
        $factor = $account !== null && $this->policy->hasSecondFactor($account);

        return [
            'invitation' => [
                'kind' => $invitation->kind->value,
                'inviter' => $inviter,
                'expires_at' => $invitation->expires_at->toIso8601String(),
                // A recovery invitation is for one account: its owner sees which.
                'account' => $invitation->kind === InvitationKind::Recovery ? $invitation->forUser?->username : null,
                // The account still has a factor of its own: a password alone will not get in (ADR-0029).
                // Told to whoever holds the link of this recovery invitation, and to nobody else.
                'second_factor' => $factor,
                // The providers whose sign-in does not prove that factor: they need the same acknowledgement.
                'unproven' => $factor ? $this->unproven($account) : [],
            ],
            'methods' => $this->methods(),
            // Task 13: redeem with an OIDC provider (the button starts its sign-in with the token).
            'oidc' => $this->oidc->buttons(),
            // Task 14: redeem with Plex (the button starts its sign-in with the token).
            'plex' => $this->loginMethods->enabled(LoginMethod::Plex),
            // Task 15: redeem behind a forward-auth proxy (the button hands the token over, then enters).
            'header' => $this->loginMethods->enabled(LoginMethod::Header),
        ];
    }

    /**
     * What a signed-in session still owes before it can go on: 'challenge' or 'enroll', null for a guest and for
     * a session that is through. The page then offers the choice instead of buttons that lead to the door.
     */
    private function owes(Request $request): ?string
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }
        $context = SessionAuthContext::of($request->session(), $user);
        if (! $this->policy->requiredInSession($user, $context) || $this->policy->isSatisfied($user, $context)) {
            return null;
        }

        return $this->policy->hasSecondFactor($user) ? 'challenge' : 'enroll';
    }

    /**
     * The upstream ways (`oidc:<slug>`, `plex`, `header`) that do not prove the account's factor by themselves.
     * An ID token that proves it ("trust if proven") is not known before the sign-in, so it is listed.
     *
     * @return list<string>
     */
    private function unproven(User $account): array
    {
        $proves = fn (LoginMethod $method, string $key): bool => $this->policy->redemptionProves($account, $method, $key, MfaEvidence::NotProven);
        $ways = array_values($this->oidc->enabled()
            ->reject(fn (OidcProvider $p): bool => $proves(LoginMethod::Oidc, $p->key()))
            ->map(fn (OidcProvider $p): string => 'oidc:'.$p->slug)
            ->all());
        foreach ([LoginMethod::Plex, LoginMethod::Header] as $method) {
            if ($this->loginMethods->enabled($method) && ! $proves($method, $method->value)) {
                $ways[] = $method->value;
            }
        }

        return $ways;
    }

    /**
     * The ways to redeem that are switched on: password and passkey here
     * (task 11); OIDC, Plex and the header add theirs (tasks 13 to 15).
     *
     * @return list<string>
     */
    private function methods(): array
    {
        $methods = [];
        foreach ([LoginMethod::Passkey, LoginMethod::Password] as $method) {
            if ($this->loginMethods->enabled($method)) {
                $methods[] = $method->value;
            }
        }

        return $methods;
    }
}
