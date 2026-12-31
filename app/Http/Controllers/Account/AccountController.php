<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Audit\Actor;
use App\Audit\AuditPresenter;
use App\Http\Controllers\Controller;
use App\Http\SelfService;
use App\Identity\DisabledSignIns;
use App\Identity\Identity;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\LoginMethodSettings;
use App\Identity\Oidc\OidcProvider;
use App\Identity\Oidc\OidcProviderRegistry;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\ConfirmationProof;
use App\Mfa\ConfirmationProofs;
use App\Mfa\MfaPolicy;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\AccountEmailState;
use App\Privacy\EmailAlreadyClaimed;
use App\Privacy\EmailClaimThrottled;
use App\Privacy\EmailConfirmation;
use App\Privacy\EmailEntryDisabled;
use App\Privacy\EmailKeyRequired;
use App\Privacy\EmailKeyUnusable;
use App\Privacy\EmailReservationBlocked;
use App\Settings\Settings;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "My account" (Account.dc.html, pre-flight K22): the frame page of the own
 * account. Task 8a puts in the account address, the addresses the sign-in
 * providers reported, the display language and the own activity; tokens (9),
 * the PGP key (10a), passkeys and TOTP (11, 12) and the sign-in methods (16)
 * add their sections.
 *
 * The account sees its own addresses in plain text, nobody else's. Changing
 * a confirmed address needs a fresh second factor (ConfirmationProof, task 11,
 * pre-flight K14); EmailConfirmation refuses it on every other path.
 */
#[SelfService]
final class AccountController extends Controller
{
    public const RECENT_ACTIVITY = 5;

    public const ACTIVITY_PAGE = 50;

    public function __construct(
        private readonly EmailConfirmation $confirmation,
        private readonly AccountEmailPolicy $policy,
        private readonly AuditPresenter $presenter,
        private readonly ConfirmationProofs $proofs,
        private readonly RecoveryCodes $codes,
        private readonly MfaPolicy $mfa,
        private readonly OidcProviderRegistry $oidc,
        private readonly LoginMethodSettings $methods,
        private readonly LoginMethodGuard $guard,
    ) {}

    public function show(#[CurrentUser] User $user): Response
    {
        $identities = $user->identities()->orderBy('id')->get();
        $providerNames = OidcProvider::namesByKey($identities->pluck('provider_key'));
        $email = AccountEmailState::of($user, $this->policy, true);

        return Inertia::render('account/Index', [
            'account' => ['username' => $user->username, 'display_name' => $user->display_name],
            'email' => $email,
            // After a recovery (ADR-0037); null once the holder has looked through the account.
            'recovery' => $this->recovery($user, $providerNames),
            'identities' => $identities->map(fn (Identity $identity) => [
                'id' => $identity->id,
                'method' => $identity->method,
                'provider_key' => $identity->provider_key,
                // The operator's name of the provider, null for every other kind and for a provider that is gone.
                'name' => $providerNames[$identity->provider_key] ?? null,
                'email' => $identity->email,
                'off' => $identity->disabled_at !== null,
            ])->values()->all(),
            // The provider's address as a proposal while the account has none;
            // taking it over is a request like any other (unique, confirmed by link).
            'suggestion' => $email['confirmed'] === null && $email['pending'] === null
                ? $identities->pluck('email')->filter()->first()
                : null,
            'security' => [
                'passkeys' => $user->passkeys()->count(),
                'two_factor' => $user->two_factor_confirmed_at !== null,
                // Task 12: since when the authenticator app counts, the recovery
                // codes left (never a code), and whether the account needs a
                // second factor and why.
                'two_factor_at' => $user->two_factor_confirmed_at?->toIso8601String(),
                'recovery' => ['remaining' => $this->codes->remaining($user), 'exists' => $this->codes->exists($user), 'total' => RecoveryCodes::COUNT],
                'mfa' => [
                    'required' => $this->mfa->requiredFor($user),
                    'everybody' => $this->mfa->requiredForEverybody(),
                ],
                // The own passkeys by name (task 11): never the credential.
                'passkey_list' => $user->passkeys()->orderBy('id')->get(['id', 'name', 'created_at', 'last_used_at', 'disabled_at'])
                    ->map(fn ($passkey) => [
                        'id' => (int) $passkey->id,
                        'name' => (string) $passkey->name,
                        'off' => $passkey->getAttribute('disabled_at') !== null,
                        'created_at' => $passkey->created_at?->toIso8601String(),
                        'last_used_at' => $passkey->last_used_at?->toIso8601String(),
                    ])->values()->all(),
            ],
            // The sign-in methods of the account (task 16; Account.dc.html "Verbundene Anmeldewege").
            'ways' => $this->ways($user, $identities),
            // The key holds the address and stays on the server; the page shows
            // its fingerprint and whether it still encrypts (expired, revoked …).
            'pgp' => self::pgpKey($user),
            // A restore held unencrypted mail back (ADR-0034); null without a hold.
            'mailHold' => WithoutKeyPolicy::holdOn(app(Settings::class), $user->id),
            'activity' => $this->presenter->present(
                AuditPresenter::involving($user)->orderByDesc('id')->limit(self::RECENT_ACTIVITY)->get(),
                $user,
            ),
        ]);
    }

    /**
     * What the account signs in with and what it may still connect: the
     * identities (never the subject), whether a password is set and how many
     * passkeys there are, and the methods the operator switched on that the
     * account has no identity at yet (one per provider).
     *
     * @param  Collection<int, Identity>  $identities
     * @return array{password: bool, password_off: bool, passkeys: int, passkeys_off: int, identities: array<int, array<string, mixed>>, only: bool, targets: array<int, array<string, mixed>>}
     */
    private function ways(User $user, Collection $identities): array
    {
        $providerNames = OidcProvider::namesByKey($identities->pluck('provider_key'));
        // A way a recovery switched off is shown as such and counts as none (ADR-0037).
        $passkeys = $user->passkeys()->whereNull('disabled_at')->count();
        // The identities of the password and of passkeys only record how the account began (LoginMethodGuard does not
        // count them): the password and the passkeys have one row of their own each.
        $local = [LoginMethod::Password->value, LoginMethod::Passkey->value];
        $list = $identities->reject(fn (Identity $identity) => in_array($identity->method, $local, true))
            ->map(fn (Identity $identity) => [
                'id' => (int) $identity->id,
                'method' => $identity->method,
                // The operator's name of the provider; null for Plex and the header, and for a provider that is gone.
                'name' => $providerNames[$identity->provider_key] ?? null,
                'linked_at' => $identity->created_at?->toIso8601String(),
                // Can it sign in now? Only a usable identity may be the one that cannot be disconnected.
                'usable' => $identity->disabled_at === null && $this->guard->identityUsable($identity->method, $identity->provider_key)
                    && (! $identity->requires_own_factor || $this->mfa->hasSecondFactor($user)),
                'off' => $identity->disabled_at !== null,
            ])->values()->all();

        $linked = $identities->pluck('provider_key')->all();
        $targets = $this->oidc->enabled()
            ->reject(fn (OidcProvider $p) => in_array($p->key(), $linked, true))
            ->map(fn (OidcProvider $p) => ['method' => LoginMethod::Oidc->value, 'provider' => $p->slug, 'name' => $p->display_name])->values()->all();
        if ($this->methods->enabled(LoginMethod::Plex) && ! in_array('plex', $linked, true)) {
            $targets[] = ['method' => LoginMethod::Plex->value, 'provider' => null, 'name' => null];
        }
        // The header identity is namespaced by the header that names the subject (`header:<name>`): one per account is enough to offer.
        if ($this->methods->enabled(LoginMethod::Header) && $identities->where('method', LoginMethod::Header->value)->isEmpty()) {
            $targets[] = ['method' => LoginMethod::Header->value, 'provider' => null, 'name' => null];
        }

        return [
            'password' => $user->hasPassword(),
            'password_off' => $user->password !== null && $user->password_disabled_at !== null,
            'passkeys' => $passkeys,
            'passkeys_off' => $user->passkeys()->whereNotNull('disabled_at')->count(),
            'identities' => $list,
            // The only way in: nothing may be disconnected or deleted (LoginMethodGuard says the last word).
            'only' => $this->guard->methods($user) <= 1,
            'targets' => $targets,
        ];
    }

    public function activity(#[CurrentUser] User $user): Response
    {
        return Inertia::render('account/Activity', [
            'entries' => $this->presenter->present(
                AuditPresenter::involving($user)->orderByDesc('id')->limit(self::ACTIVITY_PAGE)->get(),
                $user,
            ),
        ]);
    }

    /**
     * The first address needs no proof; changing a confirmed one needs a
     * fresh second factor for exactly that change (ConfirmationProof,
     * SecurityAction::ChangeEmail). The proof is used up only then.
     */
    /**
     * @param  array<int|string, string>  $providerNames
     * @return array{switched_off: list<array<string, mixed>>, waiting: array{method: string, name: string|null}|null, app: bool, factor: bool, passkeys: int, email: string|null, pgp: string|null}|null
     */
    private function recovery(User $user, array $providerNames): ?array
    {
        $disabled = app(DisabledSignIns::class);
        $entries = $disabled->entries($user);
        $pending = $disabled->pending($user);
        if ($user->recovery_review_at === null && $entries === [] && $pending === null) {
            return null;
        }
        $waiting = null;
        if ($pending !== null) {
            $identity = $pending['id'] === null ? null : $user->identities()->whereKey($pending['id'])->first();
            $waiting = ['method' => $identity === null ? $pending['way'] : $identity->method, 'name' => $identity === null ? null : ($providerNames[$identity->provider_key] ?? null)];
        }

        return [
            'switched_off' => $entries,
            'waiting' => $waiting,
            'app' => $user->two_factor_confirmed_at !== null,
            // Only a factor the account has can answer for a waiting way.
            'factor' => $this->mfa->hasSecondFactor($user),
            'passkeys' => $user->passkeys()->count(),
            'email' => $user->confirmedEmail(),
            'pgp' => $user->pgpKeyFacts()?->fingerprint,
        ];
    }

    public function updateEmail(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $valid = $request->validate(['email' => ['required', 'string', 'max:254', 'email:rfc,strict']]);
        $proof = $user->email_confirmed_at !== null
            ? $this->proofs->consume($request->session(), $user, SecurityAction::ChangeEmail)
            : null;

        return $this->request($user, (string) $valid['email'], $proof);
    }

    public function resendEmail(#[CurrentUser] User $user): RedirectResponse
    {
        // As stored now: an operator may have entered the address meanwhile.
        $pending = AccountEmailState::of($user->refresh(), $this->policy, false)['pending'];
        if ($pending === null) {
            return back()->withErrors(['email' => __('account.email.nothing_pending')]);
        }

        return $this->request($user, $pending);
    }

    private function request(User $user, string $email, ?ConfirmationProof $proof = null): RedirectResponse
    {
        try {
            $this->confirmation->request($user, $email, Actor::user($user), proof: $proof);
        } catch (EmailEntryDisabled $e) {
            // A change of the confirmed address without a proof: the page asks for the factor.
            return back()->withErrors($e->reason === 'confirmed_exists'
                ? ['confirmation' => __('confirmation.required'), 'email' => __('confirmation.required')]
                : ['email' => $e->getMessage()]);
        } catch (EmailAlreadyClaimed|EmailClaimThrottled|EmailKeyUnusable|EmailKeyRequired|EmailReservationBlocked $e) {
            return back()->withErrors(['email' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('account.email.link_sent')]);

        return back();
    }

    /**
     * From what was noted of the key (no page checks a key): the fingerprint, and `usable`, a reason of
     * InvalidRecipientKey, `unchecked` while nothing is noted yet, or null without a key.
     *
     * @return array{fingerprint: ?string, state: ?string}
     */
    private static function pgpKey(User $user): array
    {
        if ($user->pgp_public_key === null) {
            return ['fingerprint' => null, 'state' => null];
        }
        $facts = $user->pgpKeyFacts();

        return ['fingerprint' => $facts?->fingerprint, 'state' => $facts === null ? 'unchecked' : $facts->state()];
    }
}
