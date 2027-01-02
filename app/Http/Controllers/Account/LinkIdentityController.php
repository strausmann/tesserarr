<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Admin\OidcProviderController;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireConfirmation;
use App\Http\SelfService;
use App\Identity\LinkIntentService;
use App\Identity\LinkRefused;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcClient;
use App\Identity\Oidc\OidcFlow;
use App\Identity\Oidc\OidcLoginController;
use App\Identity\Oidc\OidcProvider;
use App\Identity\Oidc\OidcProviderRegistry;
use App\Identity\Oidc\OidcSignInFailed;
use App\Identity\Plex\PlexPinFlow;
use App\Identity\Plex\PlexSignInFailed;
use App\Identity\ProviderBusy;
use App\Mfa\ConfirmationProofs;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts binding one more sign-in method to the own account (Account.dc.html,
 * "Weiteren Anmeldeweg verbinden"; task 16, Spec 9.2).
 *
 * The request uses up a fresh second factor of this account (a passkey
 * assertion or a TOTP code, action `link_identity`, ConfirmationProof; not
 * `password.confirm`), makes the LinkIntent and sends the browser to the
 * provider: an OIDC provider, plex.tv, or the entry behind the forward-auth
 * proxy. The callbacks (OidcLoginController, PlexLoginController,
 * HeaderLoginController) find the intent and bind; they sign nobody in.
 *
 * Not audited here: it changes nothing but the own session and the intent;
 * the link itself is logged as identity.linked by IdentityLinker.
 */
#[SelfService]
final class LinkIdentityController extends Controller
{
    public function __construct(
        private readonly ConfirmationProofs $proofs,
        private readonly LinkIntentService $intents,
        private readonly OidcProviderRegistry $providers,
        private readonly OidcClient $oidc,
        private readonly PlexPinFlow $pins,
    ) {}

    public function store(Request $request, #[CurrentUser] User $user): Response
    {
        $valid = $request->validate([
            'method' => ['required', 'string', 'in:'.LoginMethod::Oidc->value.','.LoginMethod::Plex->value.','.LoginMethod::Header->value],
            'provider' => ['required_if:method,'.LoginMethod::Oidc->value, 'nullable', 'string', 'max:64', 'regex:/\A'.OidcProviderController::SLUG_PATTERN.'\z/'],
        ]);
        $target = LoginMethod::from((string) $valid['method']);
        $provider = $target === LoginMethod::Oidc ? ($this->providers->enabledBySlug((string) $valid['provider']) ?? abort(404)) : null;

        // After the form is valid: a refused form does not cost the proof.
        $proof = $this->proofs->consume($request->session(), $user, SecurityAction::LinkIdentity);
        if ($proof === null) {
            return RequireConfirmation::refusal($request, SecurityAction::LinkIdentity);
        }

        try {
            $this->intents->begin($user, $proof, $target, $provider === null ? null : (int) $provider->getKey(), $request->session());
            $url = match ($target) {
                LoginMethod::Oidc => $this->oidcUrl($request, $provider),
                LoginMethod::Plex => $this->pins->start(PlexPinFlow::LINK)->authUrl,
                default => route('header.enter'),
            };
        } catch (LinkRefused $refused) {
            return back()->withErrors(['link' => $refused->shown()]);
        } catch (OidcSignInFailed|PlexSignInFailed $failed) {
            $this->intents->forget($request->session());
            Log::info('Linking a sign-in method not started', ['method' => $target->value, 'reason' => $failed->reason]);

            return back()->withErrors(['link' => ProviderBusy::caused($failed) ? __('auth.provider_busy') : __('identities.refused.'.LinkRefused::FAILED)]);
        }

        // An Inertia visit cannot follow a redirect to another site: it is told to load the page.
        return $request->header('X-Inertia') ? Inertia::location($url) : redirect()->away($url);
    }

    private function oidcUrl(Request $request, OidcProvider $provider): string
    {
        $flow = OidcFlow::begin($request->session(), $provider, OidcFlow::LINK);

        return $this->oidc->authorizationUrl($provider, $flow, OidcLoginController::redirectUri($provider));
    }
}
