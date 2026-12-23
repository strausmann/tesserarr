<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Testing;

use App\Authorization\Roles;
use App\Http\Controllers\Controller;
use App\Mfa\ConfirmationProofs;
use App\Mfa\ProofKind;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Models\User;
use App\Runtime\E2eImage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * Signs a browser test in as the fixture account of a role.
 *
 * Part of the e2e image only (see App\Runtime\E2eImage). The marker is checked
 * again here, so the route does nothing even if it were registered by mistake.
 */
final class E2eLoginController extends Controller
{
    /**
     * The fixture accounts: the friend has the role "user", the operator "operator". The colleague is a second
     * "user" with something to show: an authenticator app, a passkey and a connected way, for the dialogs of the
     * keyboard cases that need them (the friend stays without any, other views count on that).
     */
    public const ROLES = ['friend' => Roles::USER, 'operator' => Roles::OPERATOR, 'colleague' => Roles::USER];

    public function __invoke(Request $request, string $role): RedirectResponse
    {
        abort_unless(E2eImage::enabled() && array_key_exists($role, self::ROLES), 404);

        $user = User::query()->firstOrCreate(
            ['username' => "e2e-{$role}"],
            [
                'display_name' => 'E2E '.ucfirst($role),
                'password' => Str::password(32),
            ],
        );
        $user->syncRoles([self::ROLES[$role]]);
        // The operator needs a second factor (task 12, MfaPolicy): the fixture
        // has an authenticator app nobody holds, a set of recovery codes, and
        // its session counts as having proved the app.
        if ($role === 'colleague') {
            $this->equipColleague($user);
        }
        if ($role === 'operator' && $user->two_factor_confirmed_at === null) {
            $user->forceFill([
                'two_factor_secret' => encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey()),
                'two_factor_confirmed_at' => now(),
            ])->save();
            app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp');
        }

        Auth::login($user);
        $request->session()->regenerate();
        // The specs share one account per role and one address, and the throttle counters of `throttle:N,M` are
        // kept per person (the framework keys them by a SHA-1 of the id, shared by all such routes) for a minute:
        // what an earlier spec used up must not make this one answer 429 (PR 281, live-status: a registration
        // refused with `X-RateLimit-Remaining: 0`, though nothing was registered for a minute). Each sign-in
        // starts with an empty counter. Only in the e2e image; production keeps its limits unchanged.
        RateLimiter::clear(sha1((string) $user->getAuthIdentifier())); // nosemgrep: php.lang.security.weak-crypto.weak-crypto (the key of the framework, not a secret)
        if ($role === 'operator' || $role === 'colleague') {
            SessionAuthContext::proveSecondFactor($request->session(), $user);
        }
        // The fixture accounts have no password anybody knows: their session
        // counts as freshly confirmed, so the pages behind a password
        // confirmation (the token page) open in the browser tests.
        $request->session()->passwordConfirmed();
        // They have no second factor either: their session holds a fresh
        // proof for issuing a token, so the token page's fixtures can issue
        // one (task 11, ConfirmationProof). Only in the e2e image.
        app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::IssueToken, ProofKind::PasswordBootstrap);
        // The operator's app is set up anew in the keyboard check of its dialog (task 12).
        if ($role === 'operator') {
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::SetupTotp, ProofKind::Totp);
            // And the browser check of the recovery codes in the history makes a new set.
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::RegenerateRecoveryCodes, ProofKind::Totp);
            // And e2e/oidc-settings.spec.ts adds an OIDC provider (task 13).
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::OidcProvider, ProofKind::Totp);
            // And e2e/plex-settings.spec.ts switches the Plex sign-in on (task 14).
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::PlexSignIn, ProofKind::Totp);
            // And e2e/header-settings.spec.ts switches the header sign-in on (task 15).
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::HeaderSignIn, ProofKind::Totp);
        }

        return redirect()->route($role === 'operator' ? 'dashboard' : 'friend.home');
    }

    /** An authenticator app nobody holds, one passkey and one connected way: set once, never doubled. */
    private function equipColleague(User $user): void
    {
        if ($user->two_factor_confirmed_at === null) {
            $user->forceFill([
                'two_factor_secret' => encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey()),
                'two_factor_confirmed_at' => now(),
            ])->save();
        }
        $user->passkeys()->firstOrCreate(
            ['credential_id' => 'e2e-colleague-key'],
            ['name' => 'E2E Key', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']],
        );
        $user->identities()->firstOrCreate(
            ['method' => 'plex', 'provider_key' => 'plex'],
            ['subject' => 'e2e-colleague-plex', 'email' => null],
        );
    }
}
