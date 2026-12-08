<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Plex;

use App\Http\Controllers\Controller;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Mfa\MfaEvidence;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamBootstrap;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in with Plex (task 14, Spec 9.2): the button posts to start(), which
 * asks plex.tv for a PIN (kept in the session) and sends the browser to the
 * approval page; plex.tv sends it back to callback(), which asks once
 * whether the PIN was approved. Public: the PIN in the session is the proof
 * that the callback answers a sign-in this browser started.
 *
 * - Only while the operator switched Plex on (`login.plex.enabled`); off
 *   answers 404 on both routes, the identities stay.
 * - The callback address is built from APP_URL, never from the request.
 * - Every failure shows one message (plex.failed); only a sign-in without
 *   an account says so (plex.no_account) and points to an invitation. The
 *   reason goes to the log as a fixed word. Neither the PIN, nor the code,
 *   nor the Plex token is ever logged.
 * - Linking an identity to the signed-in account is task 16: the intent
 *   `link` answers 501 until then (K27).
 */
final class PlexLoginController extends Controller
{
    public function __construct(
        private readonly PlexPinFlow $pins,
        private readonly PlexSignIn $signIn,
        private readonly LoginMethodSettings $methods,
        private readonly IdentityLinker $identities,
        private readonly UpstreamBootstrap $bootstrap,
    ) {}

    public function start(Request $request): Response
    {
        $this->enabled();
        $valid = $request->validate([
            'intent' => ['sometimes', 'string', 'in:'.PlexPinFlow::SIGN_IN.','.PlexPinFlow::REDEEM],
            'token' => ['required_if:intent,'.PlexPinFlow::REDEEM, 'nullable', 'string', 'max:128'],
        ]);
        $intent = (string) ($valid['intent'] ?? PlexPinFlow::SIGN_IN);

        try {
            $pin = $this->pins->start($intent, $intent === PlexPinFlow::REDEEM ? (string) $valid['token'] : null);
        } catch (PlexSignInFailed $failed) {
            return $this->failed($request, $intent, $failed);
        }

        // An Inertia visit cannot follow a redirect to another site: it is told to load the page.
        return $request->header('X-Inertia') ? Inertia::location($pin->authUrl) : redirect()->away($pin->authUrl);
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->enabled();
        $pinId = $this->pins->pendingId();
        $purpose = $pinId === null ? null : $this->pins->purpose($pinId);
        if ($pinId === null || $purpose === null) {
            $request->session()->forget('plex.pin');

            return $this->failed($request, PlexPinFlow::SIGN_IN, new PlexSignInFailed(PlexSignInFailed::PIN));
        }
        if ($purpose['intent'] === PlexPinFlow::LINK) {
            // Task 16 (K27): linking an identity to the signed-in account.
            abort(501);
        }

        try {
            $claim = $this->pins->poll($pinId);
            $approval = $this->pins->pullApproval();
            if ($claim === null) {
                // Not approved (yet): the PIN stays, the person may approve and try again until it runs out.
                throw new PlexSignInFailed(PlexSignInFailed::NOT_APPROVED);
            }
            $user = $this->signIn->complete($claim, $purpose['intent'], $purpose['invitation'], (string) $request->ip());
        } catch (PlexSignInFailed $failed) {
            return $this->failed($request, $purpose['intent'], $failed);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        // After the Login event (which starts a password context): what this sign-in was.
        SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::NotProven, PlexPinFlow::PROVIDER_KEY)->store($request->session());
        // After regenerate(): the marker is bound to the session id (written
        // before, it would never verify). Only for a sign-in or a redemption,
        // never for the link intent (answered 501 above), and only through an
        // identity that waits for no own factor (UpstreamBootstrap checks).
        $identity = $this->identities->find($claim);
        if ($approval !== null && $identity !== null) {
            $this->bootstrap->rememberPlex($request->session(), $user, $identity, $approval['started'], $approval['observed']);
        }

        return redirect()->intended(route('home'));
    }

    private function enabled(): void
    {
        abort_unless($this->methods->enabled(LoginMethod::Plex), 404);
    }

    private function failed(Request $request, string $intent, PlexSignInFailed $failed): RedirectResponse
    {
        Log::info('Plex sign-in refused', ['reason' => $failed->reason]);
        $message = $failed->reason === PlexSignInFailed::NO_ACCOUNT ? __('plex.no_account') : __('plex.failed');

        if ($intent === PlexPinFlow::REDEEM) {
            return redirect()->route('invite.show')->withErrors(['token' => $failed->reason === PlexSignInFailed::INVITATION ? __('invitations.redeem.not_redeemable') : $message]);
        }

        return redirect()->route('login')->withErrors(['plex' => $message]);
    }
}
