<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Testing;

use App\Authorization\Roles;
use App\Http\Controllers\Controller;
use App\Http\Throttle\RouteCounters;
use App\Mfa\ConfirmationProofs;
use App\Mfa\ProofKind;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\StorePasskeyForLiveSession;
use App\Models\User;
use App\Runtime\E2eImage;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use ParagonIE\ConstantTime\Base64UrlSafe;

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
     * keyboard cases that need them (the friend stays without any, other views count on that). The leaver is the
     * account e2e/remove-account.spec.ts removes; it exists only while that spec runs. The recovered one is as a
     * recovery leaves an account (e2e/recovery-notice.spec.ts), again on every sign-in. The full one holds as many
     * passkeys as an account may (e2e/passkey-limit.spec.ts). The sole one signs in with its one passkey and nothing
     * else: removing it is refused (e2e/refusals-in-sight.spec.ts). It has a stored key too, whose removal the same spec
     * sends without the confirmation.
     */
    public const ROLES = ['friend' => Roles::USER, 'operator' => Roles::OPERATOR, 'colleague' => Roles::USER, 'leaver' => Roles::USER, 'recovered' => Roles::USER, 'full' => Roles::USER, 'sole' => Roles::USER];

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
        // Parallel workers sign in as the same account at once, the first time too: the account row is locked while
        // the fixture is completed, so the second one finds it done (else two inserts collide on model_has_roles).
        $user = DB::transaction(function () use ($user, $role): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->equip($locked, $role);

            return $locked;
        });

        // `?remember=1` for the specs about what "remember me" does (e2e/session-replaced.spec.ts).
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        // The specs share one account per role and one address, and the counters of `throttle:N,M,<counter>` are
        // kept per person for a minute: what an earlier spec used up must not make this one answer 429 (live-status:
        // a registration refused with `X-RateLimit-Remaining: 0`, though nothing was registered for a minute).
        // Each sign-in starts with the numeric counters of the person empty (App\Http\Throttle\RouteCounters, one per
        // route or named group; the named per-account limiters are not emptied). Only in the e2e image; production keeps its limits unchanged.
        RouteCounters::clearFor(app(RateLimiter::class), app(Router::class), $user);
        if ($role === 'recovered') {
            SessionAuthContext::proveSecondFactor($request->session(), $user);
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::AllowSignIn, ProofKind::Totp);
        }
        if ($role === 'full') {
            SessionAuthContext::proveSecondFactor($request->session(), $user);
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::AddPasskey, ProofKind::Passkey);
            // And the refused link of e2e/refusals-in-sight.spec.ts.
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::LinkIdentity, ProofKind::Passkey);
        }
        if ($role === 'sole') {
            SessionAuthContext::proveSecondFactor($request->session(), $user);
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::RenamePasskey, ProofKind::Passkey);
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::RemovePasskey, ProofKind::Passkey);
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::PgpKey, ProofKind::Passkey);
        }
        // `?unproved=1` leaves the factor unproved, for the challenge itself (e2e/mfa-challenge.spec.ts).
        if (($role === 'operator' || $role === 'colleague') && ! $request->boolean('unproved')) {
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
            // And e2e/remove-account.spec.ts removes an account (issue #284).
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::RemoveAccount, ProofKind::Totp);
            // And e2e/header-settings.spec.ts switches the header sign-in on (task 15).
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::HeaderSignIn, ProofKind::Totp);
            // And the keyboard checks of a factor reset and of a recovery invitation (ADR-0030).
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::ResetFactors, ProofKind::Totp);
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::RecoveryLink, ProofKind::Totp);
            // And e2e/factor-required.spec.ts takes the factor for everybody back (ADR-0030).
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::MfaPolicy, ProofKind::Totp);
            // And the keyboard check deletes the role it made.
            app(ConfirmationProofs::class)->issue($request->session(), $user, SecurityAction::ChangeRole, ProofKind::Totp);
        }

        return redirect()->route($role === 'operator' ? 'dashboard' : 'friend.home');
    }

    /** Gives the account what its role needs, only what is missing. */
    private function equip(User $user, string $role): void
    {
        // Only when it differs: taking the role away and giving it again would change nothing.
        if ($user->getRoleNames()->all() !== [self::ROLES[$role]]) {
            $user->syncRoles([self::ROLES[$role]]);
        }
        // The operator needs a second factor (task 12, MfaPolicy): the fixture
        // has an authenticator app nobody holds, a set of recovery codes, and
        // its session counts as having proved the app.
        if ($role === 'colleague') {
            $this->equipColleague($user);
        }
        if ($role === 'recovered') {
            $this->equipRecovered($user);
        }
        if ($role === 'full') {
            $this->equipFull($user);
        }
        if ($role === 'sole') {
            $this->equipSole($user);
        }
        if ($role === 'operator' && $user->two_factor_confirmed_at === null) {
            $user->forceFill([
                'two_factor_secret' => encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey()),
                'two_factor_confirmed_at' => now(),
            ])->save();
            app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp');
        }
    }

    /** One passkey, the password switched off, no linked sign-in, and a stored key nothing is ever sent to. */
    private function equipSole(User $user): void
    {
        $user->forceFill([
            'password_disabled_at' => now(),
            'pgp_public_key' => "-----BEGIN PGP PUBLIC KEY BLOCK-----\ne2e\n-----END PGP PUBLIC KEY BLOCK-----",
        ])->save();
        $user->passkeys()->firstOrCreate(
            ['credential_id' => Base64UrlSafe::encodeUnpadded('e2e-sole-key')],
            ['name' => 'E2E Only Key', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']],
        );
    }

    /** As many passkeys as an account may hold, none of which a device has. */
    private function equipFull(User $user): void
    {
        for ($key = 1; $key <= StorePasskeyForLiveSession::MAX_PASSKEYS; $key++) {
            $user->passkeys()->firstOrCreate(
                ['credential_id' => Base64UrlSafe::encodeUnpadded("e2e-full-key-{$key}")],
                ['name' => "E2E Key {$key}", 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']],
            );
        }
    }

    /** An authenticator app nobody holds, the password and one linked sign-in switched off. */
    private function equipRecovered(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => $user->two_factor_secret ?? encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey()),
            'two_factor_confirmed_at' => $user->two_factor_confirmed_at ?? now(),
            'password_disabled_at' => now(),
            'recovery_review_at' => now(),
        ])->save();
        $identity = $user->identities()->firstOrCreate(['method' => 'plex', 'provider_key' => 'plex'], ['subject' => 'e2e-recovered-plex', 'email' => null]);
        $identity->forceFill(['disabled_at' => now()])->save();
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
