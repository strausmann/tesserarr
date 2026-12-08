<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use App\Http\Controllers\Controller;
use App\Identity\LoginMethod;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamBootstrap;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
 * - Linking an identity to the signed-in account is task 16: the flow of
 *   intent `link` answers 501 until then (K27).
 */
final class OidcLoginController extends Controller
{
    public function __construct(
        private readonly OidcProviderRegistry $providers,
        private readonly OidcClient $client,
        private readonly OidcSignIn $signIn,
        private readonly UpstreamBootstrap $upstream,
    ) {}

    public function start(Request $request, string $provider): Response
    {
        $model = $this->providers->enabledBySlug($provider) ?? abort(404);
        $valid = $request->validate([
            'intent' => ['sometimes', 'string', 'in:'.OidcFlow::SIGN_IN.','.OidcFlow::REDEEM],
            'token' => ['required_if:intent,'.OidcFlow::REDEEM, 'nullable', 'string', 'max:128'],
        ]);
        $intent = (string) ($valid['intent'] ?? OidcFlow::SIGN_IN);
        $flow = OidcFlow::begin($request->session(), $model, $intent, $intent === OidcFlow::REDEEM ? (string) $valid['token'] : null);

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
            // Task 16 (K27): linking an identity to the signed-in account.
            abort(501);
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

        Auth::guard('web')->login($result->user);
        $request->session()->regenerate();
        // After the Login event (which starts a password context): what this sign-in was.
        SessionAuthContext::upstream($result->user, LoginMethod::Oidc, $result->evidence, $model->key(), $result->pendingIdentityId)
            ->store($request->session());
        // After regenerate(): the marker is bound to the session id. Not for a
        // sign-in through an auto-linked identity that waits for the own
        // factor: that one is no proof for a first factor (task review I1).
        if ($result->pendingIdentityId === null) {
            $this->upstream->remember($request->session(), $result->user, $model->key(), $result->authTime, $model->max_age);
        }

        return redirect()->intended(route('home'));
    }

    /** The callback address registered at the provider, from APP_URL. */
    public static function redirectUri(OidcProvider $provider): string
    {
        return rtrim((string) config('app.url'), '/').route('oidc.callback', ['provider' => $provider->slug], false);
    }

    private function failed(Request $request, OidcProvider $provider, ?OidcFlow $flow, OidcSignInFailed $failed): RedirectResponse
    {
        Log::info('OIDC sign-in refused', ['provider' => (int) $provider->getKey(), 'reason' => $failed->reason]);
        $message = $failed->reason === OidcSignInFailed::NO_ACCOUNT ? __('oidc.no_account') : __('oidc.failed');

        if ($flow?->intent === OidcFlow::REDEEM) {
            return redirect()->route('invite.show')->withErrors(['token' => $failed->reason === OidcSignInFailed::INVITATION ? __('invitations.redeem.not_redeemable') : $message]);
        }

        return redirect()->route('login')->withErrors(['oidc' => $message]);
    }
}
