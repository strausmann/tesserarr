<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Header;

use App\Http\Controllers\Controller;
use App\Identity\DisabledSignIns;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LinkIntent;
use App\Identity\LinkIntentService;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Identity\SignInGate;
use App\Identity\SignInRefused;
use App\Identity\SignInWay;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Mfa\MfaEvidence;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamBootstrap;
use App\Models\User;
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
 *   browser has afterwards; the headers are read only here and by the switch
 *   below, never on another route.
 * - Any page of any site can send a browser to the entry. A GET therefore
 *   never changes the account of a session that is signed in: where the portal
 *   names another account, or an invitation waits to make one, the person is
 *   asked, and `POST /auth/header/switch` (switchAccount), a form of this
 *   instance with its forgery protection, does it. The answer counts for the
 *   account that was asked about: where the portal names another one by then,
 *   the person is asked again.
 * - For the account that is signed in already, the entry only leads on: no new
 *   sign-in, so nothing the session has proven is lost.
 * - `POST /auth/header/invitation` (invitation): the redeem page hands over the
 *   token of the invitation in the body (never in the URL); it waits in the
 *   session for ten minutes and is used by the next entry, once.
 * - Linking (task 16): when the signed-in session carries a LinkIntent for
 *   `header` (five minutes, used by one entry), the entry binds the proxy's
 *   identity to that account instead of signing anybody in. An intent that is
 *   missing, used or older than five minutes is ignored: the entry is an
 *   ordinary sign-in again.
 * - Every failure shows one message (header.failed); only a sign-in without an
 *   account says so (header.no_account) and points to an invitation. The reason
 *   goes to the log as a fixed word, never the subject or a header value.
 */
final class HeaderLoginController extends Controller
{
    private const INVITATION_KEY = 'header.invitation';

    /** Whom the question before a change of the account was about, as a hash. */
    private const TARGET_KEY = 'header.switch_target';

    /** How long a token handed over by the redeem page waits for the entry. */
    private const INVITATION_SECONDS = 600;

    public function __construct(
        private readonly HeaderSignIn $signIn,
        private readonly LoginMethodSettings $methods,
        private readonly IdentityLinker $identities,
        private readonly UpstreamBootstrap $bootstrap,
        private readonly LinkIntentService $intents,
        private readonly SignInGate $gate,
    ) {}

    public function enter(Request $request): Response
    {
        $claim = $this->claim($request);
        $user = $request->user();
        $intent = $user instanceof User ? $this->intents->pending($request->session(), $user, LoginMethod::Header) : null;
        if ($user instanceof User && $intent !== null) {
            return $this->link($request, $user, $intent, $claim);
        }
        if ($user instanceof User) {
            $identity = $this->identities->find($claim);
            $invited = $this->fresh($request->session()->get(self::INVITATION_KEY)) !== null;
            $other = $identity !== null ? ! $identity->user->is($user) : $invited;
            if ($other) {
                $request->session()->put(self::TARGET_KEY, self::target($claim));

                return Inertia::render('auth/HeaderSwitch', ['current' => (string) $user->display_name, 'portal' => $claim->displayName])->toResponse($request);
            }
            // A GET any page can cause: the account is the signed-in one, so the session stays as it is.
            if ($identity !== null && ! $invited) {
                return redirect()->intended(route('home'));
            }
        }

        return $this->open($request, $claim);
    }

    /** The confirmed change from the signed-in account to the one the portal names. */
    public function switchAccount(Request $request): RedirectResponse
    {
        $claim = $this->claim($request);
        if ($request->session()->pull(self::TARGET_KEY) !== self::target($claim)) {
            return redirect()->route('header.enter');
        }

        return $this->open($request, $claim);
    }

    private function claim(Request $request): IdentityClaim
    {
        $claim = $request->attributes->get(HeaderAuthMiddleware::CLAIM);
        abort_unless($claim instanceof IdentityClaim, 500);

        return $claim;
    }

    private static function target(IdentityClaim $claim): string
    {
        return hash('sha256', implode("\n", [$claim->method->value, $claim->providerKey, $claim->subject]));
    }

    /** Signs in the account of the claim, made from a waiting invitation where there is none yet. */
    private function open(Request $request, IdentityClaim $claim): RedirectResponse
    {
        $current = $request->user();
        $held = $this->fresh($request->session()->pull(self::INVITATION_KEY));
        $invitation = $held['token'] ?? null;
        try {
            $user = $this->signIn->complete($claim, $invitation, (string) $request->ip(), $held['acknowledged'] ?? false);
            $identity = $this->identities->find($claim);
            $this->gate->enter($user, SignInWay::identity($user, (int) $identity?->getKey()), before: function () use ($request, $current, $user): void {
                if ($current instanceof User && ! $current->is($user)) {
                    // Nothing of the first account goes on: not its session, not its "remember me" on this browser,
                    // not the pages the history of this browser holds.
                    Auth::guard('web')->logoutCurrentDevice();
                    $request->session()->invalidate();
                    Inertia::clearHistory();
                }
            });
        } catch (HeaderSignInFailed|SignInRefused $refused) {
            $failed = $refused instanceof HeaderSignInFailed ? $refused : new HeaderSignInFailed(match ($refused->reason) {
                SignInRefused::DISABLED => HeaderSignInFailed::DISABLED,
                SignInRefused::LOCKED => HeaderSignInFailed::LOCKED,
                default => HeaderSignInFailed::CHANGED,
            });
            // A refused switch leaves the first account signed in, and the sign-in page is for guests: said here.
            if ($current instanceof User && $request->isMethod('POST')) {
                Inertia::flash('toast', ['type' => 'error', 'message' => __('header.failed')]);
            }

            return self::refused($request, $failed, $invitation !== null);
        }
        $request->session()->regenerate();
        // After the Login event (which starts a password context): what this sign-in was.
        SessionAuthContext::upstream($user, LoginMethod::Header, MfaEvidence::NotProven, 'header', identityId: $identity === null ? null : (int) $identity->getKey())->store($request->session());
        // After regenerate(): the marker is bound to the session id. It is only an offer for the first second
        // factor; the person presses the button of the dialog to use it (UpstreamBootstrap::rememberHeader).
        if ($identity !== null) {
            app(DisabledSignIns::class)->used($identity);
            $this->bootstrap->rememberHeader($request->session(), $user, $identity);
        }

        return redirect()->intended(route('home'));
    }

    /** The entry of a signed-in account that asked to link its header identity (task 16): binds, signs nobody in. */
    private function link(Request $request, User $user, LinkIntent $intent, IdentityClaim $claim): RedirectResponse
    {
        // One attempt, whatever comes of it: the mark leaves the session first.
        $this->intents->forget($request->session());
        try {
            $this->identities->link($user, $intent, $claim);
        } catch (LinkRefused $refused) {
            // The reason as a fixed word: never the subject or a header value.
            Log::info('Header link refused', ['reason' => $refused->reason]);

            return redirect()->route('account')->withErrors(['link' => $refused->shown()]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('identities.linked', ['name' => __('identities.method.header')])]);

        return redirect()->route('account');
    }

    public function invitation(Request $request): Response
    {
        abort_unless($this->methods->enabled(LoginMethod::Header), 404);
        $token = (string) $request->validate(['token' => ['required', 'string', 'max:128']])['token'];
        if (! InvitationService::looksLikeAToken($token)) {
            return redirect()->route('invite.show')->withErrors(['token' => __('invitations.redeem.not_redeemable')]);
        }
        $request->session()->put(self::INVITATION_KEY, ['token' => $token, 'acknowledged' => $request->boolean('second_factor_acknowledged'), 'at' => CarbonImmutable::now()->getTimestamp()]);

        // An Inertia visit cannot follow a redirect that leaves its page: it is told to load the entry.
        $entry = route('header.enter');

        return $request->header('X-Inertia') ? Inertia::location($entry) : redirect($entry);
    }

    /** The response for a refused entry: back to the sign-in (or the redeem page), one message, the reason in the log. */
    public static function refused(Request $request, HeaderSignInFailed $failed, bool $redeeming = false): RedirectResponse
    {
        Log::info('Header sign-in refused', ['reason' => $failed->reason]);
        $message = match ($failed->reason) {
            HeaderSignInFailed::NO_ACCOUNT => __('header.no_account'),
            HeaderSignInFailed::DISABLED => __('auth.way_disabled'),
            default => __('header.failed'),
        };

        if ($redeeming) {
            return redirect()->route('invite.show')->withErrors(['token' => $failed->reason === HeaderSignInFailed::INVITATION ? InvitationNotRedeemable::pageMessage($failed->getPrevious()) : $message]);
        }

        return redirect()->route('login')->withErrors(['header' => $message]);
    }

    /**
     * What the redeem page handed over, as the session holds it; null when there is none or it waited too long.
     *
     * @return array{token: string, acknowledged: bool}|null
     */
    private function fresh(mixed $held): ?array
    {
        if (! is_array($held) || ! is_string($held['token'] ?? null) || ! is_int($held['at'] ?? null)) {
            return null;
        }

        return CarbonImmutable::now()->getTimestamp() - $held['at'] <= self::INVITATION_SECONDS
            ? ['token' => $held['token'], 'acknowledged' => ($held['acknowledged'] ?? false) === true]
            : null;
    }
}
