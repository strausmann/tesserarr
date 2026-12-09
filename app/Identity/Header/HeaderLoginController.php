<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Header;

use App\Http\Controllers\Controller;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Invitations\InvitationService;
use App\Mfa\MfaEvidence;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamBootstrap;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in behind a forward-auth proxy (task 15, Spec 9.2). The proxy has
 * authenticated the person and puts the identity into headers;
 * HeaderAuthMiddleware decides whether the request may speak for it and hands
 * over the claim. Here the account is found (or made from an invitation) and
 * the session starts, exactly like after an OIDC or Plex sign-in.
 *
 * - `GET /auth/header` (enter): the entry. The session it creates is all the
 *   browser has afterwards; the headers are read only here, never on another
 *   route.
 * - `POST /auth/header/invitation` (invitation): the redeem page hands over the
 *   token of the invitation in the body (never in the URL); it waits in the
 *   session for ten minutes and is used by the next entry, once.
 * - The intent `link` (task 16) answers 501 until then (K27).
 * - Every failure shows one message (header.failed); only a sign-in without an
 *   account says so (header.no_account) and points to an invitation. The reason
 *   goes to the log as a fixed word, never the subject or a header value.
 */
final class HeaderLoginController extends Controller
{
    private const INVITATION_KEY = 'header.invitation';

    private const INTENT_KEY = 'header.intent';

    /** How long a token handed over by the redeem page waits for the entry. */
    private const INVITATION_SECONDS = 600;

    public function __construct(
        private readonly HeaderSignIn $signIn,
        private readonly LoginMethodSettings $methods,
        private readonly IdentityLinker $identities,
        private readonly UpstreamBootstrap $bootstrap,
    ) {}

    public function enter(Request $request): RedirectResponse
    {
        $claim = $request->attributes->get(HeaderAuthMiddleware::CLAIM);
        abort_unless($claim instanceof IdentityClaim, 500);
        if ($request->session()->get(self::INTENT_KEY) === 'link') {
            // Task 16 (K27): linking a header identity to the signed-in account.
            abort(501);
        }

        $invitation = $this->heldInvitation($request);
        try {
            $user = $this->signIn->complete($claim, $invitation, (string) $request->ip());
        } catch (HeaderSignInFailed $failed) {
            return self::refused($request, $failed, $invitation !== null);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        // After the Login event (which starts a password context): what this sign-in was.
        SessionAuthContext::upstream($user, LoginMethod::Header, MfaEvidence::NotProven, 'header')->store($request->session());
        // After regenerate(): the marker is bound to the session id. It is only an offer for the first second
        // factor; the person presses the button of the dialog to use it (UpstreamBootstrap::rememberHeader).
        $identity = $this->identities->find($claim);
        if ($identity !== null) {
            $this->bootstrap->rememberHeader($request->session(), $user, $identity);
        }

        return redirect()->intended(route('home'));
    }

    public function invitation(Request $request): Response
    {
        abort_unless($this->methods->enabled(LoginMethod::Header), 404);
        $token = (string) $request->validate(['token' => ['required', 'string', 'max:128']])['token'];
        if (! InvitationService::looksLikeAToken($token)) {
            return redirect()->route('invite.show')->withErrors(['token' => __('invitations.redeem.not_redeemable')]);
        }
        $request->session()->put(self::INVITATION_KEY, ['token' => $token, 'at' => CarbonImmutable::now()->getTimestamp()]);

        // An Inertia visit cannot follow a redirect that leaves its page: it is told to load the entry.
        $entry = route('header.enter');

        return $request->header('X-Inertia') ? Inertia::location($entry) : redirect($entry);
    }

    /** The response for a refused entry: back to the sign-in (or the redeem page), one message, the reason in the log. */
    public static function refused(Request $request, HeaderSignInFailed $failed, bool $redeeming = false): RedirectResponse
    {
        Log::info('Header sign-in refused', ['reason' => $failed->reason]);
        $message = $failed->reason === HeaderSignInFailed::NO_ACCOUNT ? __('header.no_account') : __('header.failed');

        if ($redeeming) {
            return redirect()->route('invite.show')->withErrors(['token' => $failed->reason === HeaderSignInFailed::INVITATION ? __('invitations.redeem.not_redeemable') : $message]);
        }

        return redirect()->route('login')->withErrors(['header' => $message]);
    }

    /** The token the redeem page handed over, once; null when there is none or it waited too long. */
    private function heldInvitation(Request $request): ?string
    {
        $held = $request->session()->pull(self::INVITATION_KEY);
        if (! is_array($held) || ! is_string($held['token'] ?? null) || ! is_int($held['at'] ?? null)) {
            return null;
        }

        return CarbonImmutable::now()->getTimestamp() - $held['at'] <= self::INVITATION_SECONDS ? $held['token'] : null;
    }
}
