<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Plex;

use App\Http\Controllers\Controller;
use App\Identity\DisabledSignIns;
use App\Identity\IdentityLinker;
use App\Identity\LinkIntentService;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Identity\ProviderBusy;
use App\Identity\SignInGate;
use App\Identity\SignInRefused;
use App\Identity\SignInWay;
use App\Invitations\InvitationNotRedeemable;
use App\Mfa\MfaEvidence;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamBootstrap;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
 * - Linking an identity to the signed-in account (task 16): a PIN of intent
 *   `link` (started by LinkIdentityController) binds the Plex account to the
 *   account of the LinkIntent and signs nobody in.
 */
final class PlexLoginController extends Controller
{
    public function __construct(
        private readonly PlexPinFlow $pins,
        private readonly PlexSignIn $signIn,
        private readonly LoginMethodSettings $methods,
        private readonly IdentityLinker $identities,
        private readonly UpstreamBootstrap $bootstrap,
        private readonly LinkIntentService $intents,
        private readonly SignInGate $gate,
    ) {}

    public function start(Request $request): Response
    {
        $this->enabled();
        $valid = $request->validate([
            'intent' => ['sometimes', 'string', 'in:'.PlexPinFlow::SIGN_IN.','.PlexPinFlow::REDEEM],
            'token' => ['required_if:intent,'.PlexPinFlow::REDEEM, 'nullable', 'string', 'max:128'],
            'second_factor_acknowledged' => ['sometimes', 'boolean'],
        ]);
        $intent = (string) ($valid['intent'] ?? PlexPinFlow::SIGN_IN);

        try {
            $pin = $this->pins->start($intent, $intent === PlexPinFlow::REDEEM ? (string) $valid['token'] : null, $request->boolean('second_factor_acknowledged'));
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
            return $this->link($request, $pinId);
        }

        try {
            $claim = $this->pins->poll($pinId);
            $approval = $this->pins->pullApproval();
            if ($claim === null) {
                // Not approved (yet): the PIN stays, the person may approve and try again until it runs out.
                throw new PlexSignInFailed(PlexSignInFailed::NOT_APPROVED);
            }
            $user = $this->signIn->complete($claim, $purpose['intent'], $purpose['invitation'], (string) $request->ip(), $purpose['acknowledged']);
        } catch (PlexSignInFailed $failed) {
            return $this->failed($request, $purpose['intent'], $failed);
        }

        $identity = $this->identities->find($claim);
        try {
            $this->gate->enter($user, SignInWay::identity($user, (int) $identity?->getKey()));
        } catch (SignInRefused $refused) {
            return $this->failed($request, $purpose['intent'], new PlexSignInFailed(match ($refused->reason) {
                SignInRefused::DISABLED => PlexSignInFailed::DISABLED,
                SignInRefused::LOCKED => PlexSignInFailed::LOCKED,
                default => PlexSignInFailed::CHANGED,
            }));
        }
        $request->session()->regenerate();
        // After the Login event (which starts a password context): what this sign-in was.
        SessionAuthContext::upstream($user, LoginMethod::Plex, MfaEvidence::NotProven, PlexPinFlow::PROVIDER_KEY, identityId: $identity === null ? null : (int) $identity->getKey())->store($request->session());
        if ($identity !== null) {
            app(DisabledSignIns::class)->used($identity);
        }
        // After regenerate(): the marker is bound to the session id (written
        // before, it would never verify). Only for a sign-in or a redemption,
        // never for the link intent (answered 501 above), and only through an
        // identity that waits for no own factor (UpstreamBootstrap checks).
        if ($approval !== null && $identity !== null) {
            $this->bootstrap->rememberPlex($request->session(), $user, $identity, $approval['started'], $approval['observed']);
        }

        return redirect()->intended(route('home'));
    }

    /**
     * The callback of a link PIN (task 16): asks plex.tv once, and binds the
     * account that approved to the account of the LinkIntent. Nobody is
     * signed in, the session stays as it is, and no first-factor proof is
     * remembered.
     */
    private function link(Request $request, int $pinId): RedirectResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            // A link PIN without a signed-in account is none: back to the sign-in, nothing bound.
            $request->session()->forget('plex.pin');
            Log::info('Plex link refused', ['reason' => LinkRefused::NO_INTENT]);

            return redirect()->route('login')->withErrors(['plex' => __('plex.failed')]);
        }

        try {
            $intent = $this->intents->pending($request->session(), $user, LoginMethod::Plex) ?? throw new LinkRefused(LinkRefused::NO_INTENT);
            $claim = $this->pins->poll($pinId);
            $this->pins->pullApproval();
            if ($claim === null) {
                // Not approved: nothing to bind. A new link asks for a new confirmation.
                throw new LinkRefused(LinkRefused::NOT_APPROVED);
            }
            $this->identities->link($user, $intent, $claim);
        } catch (PlexSignInFailed $failed) {
            return $this->linkRefused($request, new LinkRefused(LinkRefused::FAILED, $failed), $failed->reason);
        } catch (LinkRefused $refused) {
            return $this->linkRefused($request, $refused);
        }

        $request->session()->forget('plex.pin');
        $this->intents->forget($request->session());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('identities.linked', ['name' => 'Plex'])]);

        return redirect()->route('account');
    }

    private function linkRefused(Request $request, LinkRefused $refused, ?string $detail = null): RedirectResponse
    {
        // The reason as a fixed word: never the PIN, the code, the Plex token or the account.
        Log::info('Plex link refused', ['reason' => $refused->reason, 'detail' => $detail]);
        $request->session()->forget('plex.pin');
        $this->intents->forget($request->session());

        return redirect()->route('account')->withErrors(['link' => ProviderBusy::caused($refused) ? __('auth.provider_busy') : $refused->shown()]);
    }

    private function enabled(): void
    {
        abort_unless($this->methods->enabled(LoginMethod::Plex), 404);
    }

    private function failed(Request $request, string $intent, PlexSignInFailed $failed): RedirectResponse
    {
        Log::info('Plex sign-in refused', ['reason' => $failed->reason]);
        $message = ProviderBusy::caused($failed) ? __('auth.provider_busy') : match ($failed->reason) {
            PlexSignInFailed::NO_ACCOUNT => __('plex.no_account'),
            PlexSignInFailed::DISABLED => __('auth.way_disabled'),
            default => __('plex.failed'),
        };

        if ($intent === PlexPinFlow::REDEEM) {
            return redirect()->route('invite.show')->withErrors(['token' => $failed->reason === PlexSignInFailed::INVITATION ? InvitationNotRedeemable::pageMessage($failed->getPrevious()) : $message]);
        }

        return redirect()->route('login')->withErrors(['plex' => $message]);
    }
}
