<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Invite;

use App\Http\Controllers\Controller;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Invitations\SetupCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The first run (task 11, Spec 9.1): while no operator exists, "/" shows the
 * setup page; whoever enters the one-time setup code (from the log or
 * `artisan tesserarr:setup-code`) and chooses a password or a passkey
 * becomes the first operator. Once an operator exists, the page is gone (404).
 *
 * The code is redeemed like an invitation: reserved here, completed by
 * FirstFactorController. Throttled per address (limiter `setup`) and on refused
 * codes in total; the valid code never meets the total limit.
 */
final class SetupController extends Controller
{
    /**
     * Refused codes an hour over all addresses. It keeps strangers quiet and is no protection of the code: that is
     * 32 random bytes (256 bits), which no rate of guesses reaches within its hours of validity.
     */
    public const REFUSALS_PER_HOUR = 300;

    public function __construct(
        private readonly SetupCode $setup,
        private readonly InvitationService $invitations,
        private readonly LoginMethodSettings $loginMethods,
        private readonly ReservationGate $gate,
    ) {}

    /**
     * The code form, or the first-factor step while this session holds a
     * setup reservation: a refused password (redirect back) and a reload come
     * back to the step.
     */
    public function show(Request $request): Response
    {
        abort_unless($this->setup->isOpen(), 404);

        return Inertia::render('setup/Setup', ['reservation' => $this->heldReservation($request), 'methods' => $this->methods()]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->setup->isOpen(), 404);
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:128']])['code'];
        $code = trim($code);

        $invitation = InvitationService::looksLikeAToken($code)
            ? Invitation::query()->open()->where('token_hash', Invitation::hashOf($code))->first()
            : null;
        if ($invitation === null || $invitation->kind !== InvitationKind::Setup) {
            return $this->refused();
        }

        try {
            $reservation = $this->invitations->reserve($code, (string) $request->ip());
        } catch (InvitationNotRedeemable) {
            return $this->refused();
        }
        $reservation->store($request->session());

        return redirect()->route('setup.show');
    }

    private function refused(): RedirectResponse
    {
        // Counted and limited only here: a valid code never gets this far.
        abort_if(RateLimiter::tooManyAttempts('setup.refused', self::REFUSALS_PER_HOUR), 429);
        RateLimiter::hit('setup.refused', 3600);

        return back()->withErrors(['code' => __('setup.code_invalid')]);
    }

    /** @return array{invitation: int, until: string}|null */
    private function heldReservation(Request $request): ?array
    {
        $held = $request->session()->get('invitation.reservations', []);
        foreach (is_array($held) ? array_keys($held) : [] as $id) {
            try {
                $reservation = $this->gate->current($request, (int) $id);
            } catch (HttpException) {
                continue;
            }
            if ($reservation->kind === InvitationKind::Setup) {
                return ['invitation' => $reservation->invitationId, 'until' => $reservation->until->toIso8601String()];
            }
        }

        return null;
    }

    /** @return list<string> */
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
