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
use Inertia\Inertia;
use Inertia\Response;

/**
 * The first run (task 11, Spec 9.1): while no operator exists, "/" shows the
 * setup page; whoever enters the one-time setup code (from the log or
 * `artisan tesserarr:setup-code`) and chooses a password or a passkey
 * becomes the first operator. Once an operator exists, the page is gone (404).
 *
 * The code is redeemed like an invitation: reserved here, completed by
 * FirstFactorController. Throttled to 5 attempts a minute per address and 20
 * an hour in total (limiter `setup`).
 */
final class SetupController extends Controller
{
    public function __construct(
        private readonly SetupCode $setup,
        private readonly InvitationService $invitations,
        private readonly LoginMethodSettings $loginMethods,
    ) {}

    public function show(): Response
    {
        abort_unless($this->setup->isOpen(), 404);

        return Inertia::render('setup/Setup', ['reservation' => null, 'methods' => $this->methods()]);
    }

    public function store(Request $request): Response|RedirectResponse
    {
        abort_unless($this->setup->isOpen(), 404);
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:128']])['code'];
        $code = trim($code);

        $invitation = InvitationService::looksLikeAToken($code)
            ? Invitation::query()->open()->where('token_hash', Invitation::hashOf($code))->first()
            : null;
        if ($invitation === null || $invitation->kind !== InvitationKind::Setup) {
            return back()->withErrors(['code' => __('setup.code_invalid')]);
        }

        try {
            $reservation = $this->invitations->reserve($code, (string) $request->ip());
        } catch (InvitationNotRedeemable) {
            return back()->withErrors(['code' => __('setup.code_invalid')]);
        }
        $reservation->store($request->session());

        return Inertia::render('setup/Setup', [
            'reservation' => ['invitation' => $reservation->invitationId, 'until' => $reservation->until->toIso8601String()],
            'methods' => $this->methods(),
        ]);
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
