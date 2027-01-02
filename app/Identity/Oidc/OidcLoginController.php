<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use App\Http\Controllers\Controller;
use App\Identity\LinkIntentService;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Identity\ProviderBusy;
use App\Identity\SignInGate;
use App\Identity\SignInRefused;
use App\Identity\SignInWay;
use App\Invitations\InvitationNotRedeemable;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamBootstrap;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in with an OIDC provider (task 13, Spec 9.2, 16.14): the button of a
 * provider posts to start(), which sends the browser to the provider with a
 * new flow (state, nonce, PKCE) of that provider in the session; the
 * provider sends it back to callback(). Public: the flow in the session is
 * the proof that the callback answers a sign-in this browser started.
 *
 * - Only enabled providers (OidcProviderRegistry); a disabled or unknown
 *   one answers 404, its identities stay.
 * - The redirect URI is built from APP_URL, never from the request.
 * - Every failure shows one message (oidc.failed); only a sign-in without
 *   an account says so (oidc.no_account) and points to an invitation. The
 *   reason goes to the log as a fixed word, with the provider id.
 * - Linking an identity to the signed-in account (task 16): a flow of intent
 *   `link` (started by LinkIdentityController, never by start()) binds the
 *   identity to the account of the LinkIntent and signs nobody in.
 */
final class OidcLoginController extends Controller
{
    public function __construct(
        private readonly OidcProviderRegistry $providers,
        private readonly OidcClient $client,
        private readonly OidcSignIn $signIn,
        private readonly UpstreamBootstrap $upstream,
        private readonly LinkIntentService $intents,
        private readonly SignInGate $gate,
    ) {}

    public function start(Request $request, string $provider): Response
    {
        $model = $this->providers->enabledBySlug($provider) ?? abort(404);
        $valid = $request->validate([
            'intent' => ['sometimes', 'string', 'in:'.OidcFlow::SIGN_IN.','.OidcFlow::REDEEM],
            'token' => ['required_if:intent,'.OidcFlow::REDEEM, 'nullable', 'string', 'max:128'],
            'second_factor_acknowledged' => ['sometimes', 'boolean'],
        ]);
        $intent = (string) ($valid['intent'] ?? OidcFlow::SIGN_IN);
        $flow = OidcFlow::begin($request->session(), $model, $intent, $intent === OidcFlow::REDEEM ? (string) $valid['token'] : null, $request->boolean('second_factor_acknowledged'));

        try {
            $url = $this->client->authorizationUrl($model, $flow, self::redirectUri($model));
        } catch (OidcSignInFailed $failed) {
            return $this->failed($request, $model, $flow, $failed);
        }

        // An Inertia visit cannot follow a redirect to another site: it is told to load the page.
        return $request->header('X-Inertia') ? Inertia::location($url) : redirect()->away($url);
    }

    public function callback(Request $request, string $provider): RedirectResponse|Response
    {
        $model = $this->providers->enabledBySlug($provider) ?? abort(404);
        $state = $request->query('state');
        $flow = OidcFlow::pull($request->session(), $model, is_string($state) ? $state : '');
        if ($flow === null) {
            return $this->failed($request, $model, null, new OidcSignInFailed(OidcSignInFailed::STATE));
        }
        if ($flow->intent === OidcFlow::LINK) {
            return $this->link($request, $model, $flow);
        }
        $code = $request->query('code');
        if ($request->query('error') !== null || ! is_string($code) || $code === '') {
            return $this->failed($request, $model, $flow, new OidcSignInFailed(OidcSignInFailed::PROVIDER_ERROR));
        }

        try {
            $claims = $this->client->claims($model, $flow, $code, self::redirectUri($model));
            $result = $this->signIn->complete($model, $claims, $flow, (string) $request->ip());
        } catch (OidcSignInFailed $failed) {
            return $this->failed($request, $model, $flow, $failed);
        }

        try {
            $this->gate->enter($result->user, SignInWay::identity($result->user, (int) $result->identityId));
        } catch (SignInRefused $refused) {
            return $this->failed($request, $model, $flow, new OidcSignInFailed(match ($refused->reason) {
                SignInRefused::DISABLED => OidcSignInFailed::DISABLED,
                SignInRefused::LOCKED => OidcSignInFailed::LOCKED,
                default => OidcSignInFailed::CHANGED,
            }));
        }
        $request->session()->regenerate();
        // After the Login event (which starts a password context): what this sign-in was.
        SessionAuthContext::upstream($result->user, LoginMethod::Oidc, $result->evidence, $model->key(), $result->pendingIdentityId, $result->identityId)
            ->store($request->session());
        // After regenerate(): the marker is bound to the session id. Not for a
        // sign-in through an auto-linked identity that waits for the own
        // factor: that one is no proof for a first factor (task review I1).
        if ($result->pendingIdentityId === null) {
            $this->upstream->remember($request->session(), $result->user, $model->key(), $result->authTime, $model->max_age);
        }

        return redirect()->intended(route('home'));
    }

    /**
     * The callback of a link flow (task 16): the provider answered the
     * account holder who confirmed linking. Nobody is signed in, the session
     * stays as it is, and nothing is written for a first-factor proof.
     */
    private function link(Request $request, OidcProvider $provider, OidcFlow $flow): RedirectResponse
    {
        $user = $request->user();
        $session = $request->session();
        if (! $user instanceof User) {
            // A link flow without a signed-in account is none: back to the sign-in, nothing bound.
            Log::info('OIDC link refused', ['provider' => (int) $provider->getKey(), 'reason' => LinkRefused::NO_INTENT]);

            return redirect()->route('login')->withErrors(['oidc' => __('oidc.failed')]);
        }

        $code = $request->query('code');
        try {
            $intent = $this->intents->pending($session, $user, LoginMethod::Oidc) ?? throw new LinkRefused(LinkRefused::NO_INTENT);
            if ($request->query('error') !== null || ! is_string($code) || $code === '') {
                throw new LinkRefused(LinkRefused::FAILED);
            }
            $claims = $this->client->claims($provider, $flow, $code, self::redirectUri($provider));
            $this->signIn->link($provider, $claims, $user, $intent);
        } catch (OidcSignInFailed $failed) {
            return $this->linkRefused($request, $provider, new LinkRefused(LinkRefused::FAILED, $failed), $failed->reason);
        } catch (LinkRefused $refused) {
            return $this->linkRefused($request, $provider, $refused);
        }

        $this->intents->forget($session);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('identities.linked', ['name' => $provider->display_name])]);

        return redirect()->route('account');
    }

    private function linkRefused(Request $request, OidcProvider $provider, LinkRefused $refused, ?string $detail = null): RedirectResponse
    {
        // The reason as a fixed word and the provider id: never the subject, the code or an address.
        Log::info('OIDC link refused', ['provider' => (int) $provider->getKey(), 'reason' => $refused->reason, 'detail' => $detail]);
        $this->intents->forget($request->session());

        return redirect()->route('account')->withErrors(['link' => ProviderBusy::caused($refused) ? __('auth.provider_busy') : $refused->shown()]);
    }

    /** The callback address registered at the provider, from APP_URL. */
    public static function redirectUri(OidcProvider $provider): string
    {
        return rtrim((string) config('app.url'), '/').route('oidc.callback', ['provider' => $provider->slug], false);
    }

    private function failed(Request $request, OidcProvider $provider, ?OidcFlow $flow, OidcSignInFailed $failed): RedirectResponse
    {
        Log::info('OIDC sign-in refused', ['provider' => (int) $provider->getKey(), 'reason' => $failed->reason]);
        $message = ProviderBusy::caused($failed) ? __('auth.provider_busy') : match ($failed->reason) {
            OidcSignInFailed::NO_ACCOUNT => __('oidc.no_account'),
            OidcSignInFailed::DISABLED => __('auth.way_disabled'),
            default => __('oidc.failed'),
        };

        if ($flow?->intent === OidcFlow::REDEEM) {
            return redirect()->route('invite.show')->withErrors(['token' => $failed->reason === OidcSignInFailed::INVITATION ? InvitationNotRedeemable::pageMessage($failed->getPrevious()) : $message]);
        }

        return redirect()->route('login')->withErrors(['oidc' => $message]);
    }
}
