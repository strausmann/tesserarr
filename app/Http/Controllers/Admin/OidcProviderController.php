<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Http\Controllers\Controller;
use App\Identity\Identity;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\Oidc\OidcEndpointPolicy;
use App\Identity\Oidc\OidcLoginController;
use App\Identity\Oidc\OidcProvider;
use App\Identity\Oidc\OidcProviderLogos;
use App\Identity\Oidc\ProviderAddressRefused;
use App\Identity\SignInMethodsInUse;
use App\Mfa\ConfirmationProofs;
use App\Mfa\LiveSession;
use App\Mfa\SecurityAction;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The OIDC providers of the sign-in settings (task 13, Settings-Auth.dc.html,
 * part "OIDC-Anbieter"): add, change, switch on or off, remove. Needs
 * `login_methods.manage` (route `can:`).
 *
 * - The issuer must be an https address without user info; an address
 *   literal of a private range is refused here already (OidcEndpointPolicy).
 *   Whether its host resolves to a private address is checked at every
 *   request to the provider, against TESSERARR_OIDC_PRIVATE_HOSTS.
 * - The client secret is write-only: the page learns only whether one is
 *   stored; an empty field on update keeps it.
 * - "Trust if proven" exists for OIDC only (UpstreamMfaTrust::availableFor).
 * - The logo is an uploaded PNG, JPEG or WebP, set and removed on its own
 *   (uploadLogo, removeLogo; OidcProviderLogos, operator ruling 08.12.2026).
 * - Removing a provider removes its identities and needs a fresh second
 *   factor, as adding one. Switching it off keeps them. Both are refused while
 *   an account would be left without a usable way to sign in, and the answer
 *   names how many (LoginMethodGuard::assertNoneLockedOut, ADR-0025, #222).
 *
 * - Adding a provider, and changing its issuer, client ID, trust, max_age or
 *   auto-link, needs a fresh second factor (SecurityAction::OidcProvider);
 *   each of these changes gets its own audit entry with the old and new value.
 * - Issuer and client ID are fixed while the provider has identities: they
 *   name whose `sub` an identity is. Switching the IdP means a new provider.
 *
 * Every change is logged with the changed field names, never a value of the
 * secret.
 */
final class OidcProviderController extends Controller
{
    use RefusesGuardedChanges;

    /** The slug in the provider's sign-in and callback addresses. */
    public const SLUG_PATTERN = '[a-z0-9][a-z0-9-]{0,62}';

    /** The settings whose change needs a fresh proof and gets an audit entry of its own, with old and new value. */
    public const SECURITY_FIELDS = ['issuer', 'client_id', 'mfa_trust', 'max_age', 'auto_link_by_verified_email'];

    /** The settings that name whose `sub` an identity is: fixed while the provider has identities. */
    public const IDENTITY_FIELDS = ['issuer', 'client_id'];

    private const FIELDS = ['slug', 'display_name', 'issuer', 'client_id', 'scopes', 'enabled', 'mfa_trust', 'max_age', 'sort_order', 'auto_link_by_verified_email'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OidcEndpointPolicy $policy,
        private readonly ConnectionInterface $db,
        private readonly ConfirmationProofs $proofs,
        private readonly OidcProviderLogos $logos,
        private readonly LoginMethodGuard $loginMethods,
    ) {}

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $valid = $this->validated($request, null);
        if (! $this->confirmed($request, $user)) {
            return back()->withErrors(['confirmation' => __('confirmation.required')]);
        }
        LiveSession::write(function () use ($valid, $user): void {
            $provider = OidcProvider::query()->create($valid);
            $this->audit->record(AuditAction::OidcProviderCreated, Actor::user($user), $provider, ['changed' => array_keys($valid)]);
            $this->recordSecurityChanges($provider, $user, array_fill_keys(self::SECURITY_FIELDS, null));
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('oidc.saved')]);

        return back();
    }

    public function update(Request $request, int $provider, #[CurrentUser] User $user): RedirectResponse|JsonResponse
    {
        // Looked up here, after `can:`: an account without the permission learns nothing about ids.
        $oidcProvider = OidcProvider::query()->findOrFail($provider);
        // A form sends the state it showed: the row read just now says nothing about a tab that was left open.
        // A caller that names none is answered as before.
        $shown = $request->validate(['version' => ['sometimes', 'string', 'max:64']])['version'] ?? null;
        if ($shown !== null && ! hash_equals(self::version($oidcProvider), $shown)) {
            throw ValidationException::withMessages(['enabled' => __('oidc.changed_meanwhile')]);
        }
        $valid = $this->validated($request, $oidcProvider);
        $before = $this->securityValues($oidcProvider);
        $oidcProvider->fill($valid);
        $changed = array_keys($oidcProvider->getDirty());

        // Identities are (provider id, sub): another issuer or client would hand
        // their subjects to accounts that never signed in there. Change the IdP
        // as a new provider instead (security review, task 13).
        if (array_intersect($changed, self::IDENTITY_FIELDS) !== [] && $this->hasIdentities($oidcProvider)) {
            throw ValidationException::withMessages(['issuer' => __('oidc.identity_fields_locked')]);
        }
        if (array_intersect($changed, self::SECURITY_FIELDS) !== [] && ! $this->confirmed($request, $user)) {
            return back()->withErrors(['confirmation' => __('confirmation.required')]);
        }
        // The stored client secret was given for one issuer: another one gets it only when it is typed again.
        if (in_array('issuer', $changed, true) && ! in_array('client_secret', array_keys($valid), true)) {
            throw ValidationException::withMessages(['client_secret' => __('oidc.client_secret_required')]);
        }

        // Again under the row lock: an OIDC sign-in that binds an identity holds
        // the row FOR SHARE (OidcSignIn::whileProviderUnchanged), so an identity
        // made meanwhile is seen here, or the sign-in sees the new issuer.
        // Switching a provider off takes its way in from every account that has no other one (ADR-0025).
        $switchingOff = in_array('enabled', $changed, true) && ! $oidcProvider->enabled;
        $committed = '';
        try {
            $this->db->transaction(function () use ($oidcProvider, $changed, $switchingOff, &$committed): void {
                // What is changed, confirmed and logged above is the row as it was read. Another operator wrote it
                // since then: nothing is written over their change.
                $this->assertUnchanged($oidcProvider, $this->lockProviderThenActor($oidcProvider));
                if (array_intersect($changed, self::IDENTITY_FIELDS) !== [] && $this->hasIdentities($oidcProvider)) {
                    throw ValidationException::withMessages(['issuer' => __('oidc.identity_fields_locked')]);
                }
                if ($switchingOff) {
                    $this->loginMethods->assertNoneLockedOut(LoginMethod::Oidc->value, $oidcProvider->key(), fn () => $oidcProvider->save());
                } else {
                    $oidcProvider->save();
                }
                // Read under the lock: exactly what this change leaves, nobody else's write in it.
                $committed = self::version($oidcProvider->fresh() ?? $oidcProvider);
            });
        } catch (SignInMethodsInUse $inUse) {
            $this->audit->record(AuditAction::OidcProviderChanged, Actor::user($user), $oidcProvider, ['changed' => $changed, 'affected' => $inUse->affected], AuditOutcome::Denied);

            return $this->refuseInUse($request, $inUse, 'enabled');
        }
        if ($changed !== []) {
            $this->audit->record(AuditAction::OidcProviderChanged, Actor::user($user), $oidcProvider, ['changed' => $changed]);
            $this->recordSecurityChanges($oidcProvider, $user, $before);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('oidc.saved')]);
        // The open form follows this state, not the one of a later read of the page.
        Inertia::flash('oidc_version', $committed);

        return back();
    }

    public function destroy(Request $request, int $provider, #[CurrentUser] User $user): RedirectResponse|JsonResponse
    {
        $oidcProvider = OidcProvider::query()->findOrFail($provider);
        // It takes every account's way in through this provider (task review M6).
        if (! $this->confirmed($request, $user)) {
            return back()->withErrors(['confirmation' => __('confirmation.required')]);
        }
        try {
            $removed = $this->db->transaction(function () use ($oidcProvider): int {
                // A sign-in that binds an identity holds the row FOR SHARE, so no
                // identity is made after the delete below and left without its provider.
                // The row as it is under the lock: saved from the one read above, a switch-off of a provider that
                // was switched on since then would write nothing, and the check below would count nobody.
                $locked = $this->lockProviderThenActor($oidcProvider);
                $identities = Identity::query()->where('method', LoginMethod::Oidc->value)->where('provider_key', $locked->key());
                // Refused while an account would be left without a usable way in (ADR-0025). The count looks at the
                // identities, so the check only switches the provider off; they are removed after it.
                $this->loginMethods->assertNoneLockedOut(LoginMethod::Oidc->value, $locked->key(), function () use ($locked, $identities): void {
                    (clone $identities)->orderBy('id')->lockForUpdate()->pluck('id');
                    $locked->forceFill(['enabled' => false])->save();
                });
                $count = (clone $identities)->delete();
                $locked->delete();

                return $count;
            });
        } catch (SignInMethodsInUse $inUse) {
            $this->audit->record(AuditAction::OidcProviderDeleted, Actor::user($user), null, ['provider' => (int) $oidcProvider->getKey(), 'affected' => $inUse->affected], AuditOutcome::Denied);

            return $this->refuseInUse($request, $inUse, 'provider');
        }
        $this->audit->record(AuditAction::OidcProviderDeleted, Actor::user($user), null, ['provider' => (int) $oidcProvider->getKey(), 'identities' => $removed]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('oidc.removed')]);

        return back();
    }

    /** The refusal of ADR-0025: 422 `login_method_in_use` with the number of accounts, on the field of the change. */
    private function refuseInUse(Request $request, SignInMethodsInUse $inUse, string $field): RedirectResponse|JsonResponse
    {
        return $this->refuse($request, 'login_method_in_use', 422, $field, __('signin_settings.in_use', ['count' => $inUse->affected]), extra: ['affected' => $inUse->affected]);
    }

    /** Sets or replaces the logo of a provider (operator ruling 08.12.2026); checked on its content. */
    public function uploadLogo(Request $request, int $provider, #[CurrentUser] User $user): RedirectResponse
    {
        $oidcProvider = OidcProvider::query()->findOrFail($provider);
        $file = $request->validate(['logo' => ['required', 'file']])['logo'];
        $logo = OidcProviderLogos::read($file);
        $this->db->transaction(function () use ($oidcProvider, $logo, $user): void {
            $this->lockProviderThenActor($oidcProvider);
            $this->logos->put($oidcProvider, $logo['bytes'], $logo['type']);
            $this->audit->record(AuditAction::OidcProviderChanged, Actor::user($user), $oidcProvider, ['changed' => ['logo']]);
        }, 3);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('oidc.logo.saved')]);

        return back();
    }

    public function removeLogo(int $provider, #[CurrentUser] User $user): RedirectResponse
    {
        $oidcProvider = OidcProvider::query()->findOrFail($provider);
        $this->db->transaction(function () use ($oidcProvider, $user): void {
            $this->lockProviderThenActor($oidcProvider);
            if ($this->logos->remove($oidcProvider)) {
                $this->audit->record(AuditAction::OidcProviderChanged, Actor::user($user), $oidcProvider, ['changed' => ['logo']]);
            }
        }, 3);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('oidc.logo.removed')]);

        return back();
    }

    /**
     * The order of a sign-in that binds an identity, and of a link (OidcSignIn::whileProviderUnchanged): the row of the
     * provider first, the account after it. The other way round, two sessions of one operator could deadlock.
     *
     * Returns the provider as it is under the lock; one that is gone by then is not found (404).
     */
    private function lockProviderThenActor(OidcProvider $provider): OidcProvider
    {
        $locked = OidcProvider::query()->whereKey($provider->getKey())->lockForUpdate()->firstOrFail();
        LiveSession::lockActor();

        return $locked;
    }

    /** Refuses a change that was made up from another state of the provider than the locked one. */
    private function assertUnchanged(OidcProvider $read, OidcProvider $locked): void
    {
        foreach ([...self::FIELDS, 'client_secret'] as $field) {
            if ($read->getRawOriginal($field) !== $locked->getRawOriginal($field)) {
                throw ValidationException::withMessages(['enabled' => __('oidc.changed_meanwhile')]);
            }
        }
    }

    /** Which stored state of the settings a page showed. Keyed: the stored secret is part of it, encrypted. */
    private static function version(OidcProvider $provider): string
    {
        $state = array_map(fn (string $field) => $provider->getRawOriginal($field), [...self::FIELDS, 'client_secret']);

        return hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function hasIdentities(OidcProvider $provider): bool
    {
        return Identity::query()->where('method', LoginMethod::Oidc->value)->where('provider_key', $provider->key())->exists();
    }

    /** Uses the proof of SecurityAction::OidcProvider up; false when there is none. */
    private function confirmed(Request $request, User $user): bool
    {
        return $this->proofs->consume($request->session(), $user, SecurityAction::OidcProvider) !== null;
    }

    /** @return array<string, string|int|bool|null> */
    private function securityValues(OidcProvider $provider): array
    {
        $values = [];
        foreach (self::SECURITY_FIELDS as $field) {
            $value = $provider->getAttribute($field);
            $values[$field] = $value instanceof UpstreamMfaTrust ? $value->value : $value;
        }

        return $values;
    }

    /** @param  array<string, string|int|bool|null>  $before */
    private function recordSecurityChanges(OidcProvider $provider, User $user, array $before): void
    {
        foreach ($this->securityValues($provider) as $field => $after) {
            if ($before[$field] !== $after) {
                $this->audit->record(AuditAction::OidcProviderSecurityChanged, Actor::user($user), $provider, ['field' => $field, 'from' => $before[$field], 'to' => $after]);
            }
        }
    }

    /**
     * The providers for the settings page, with the address to register at
     * the provider and the number of connected accounts.
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(): array
    {
        $counts = Identity::query()->where('method', LoginMethod::Oidc->value)
            ->selectRaw('provider_key, count(distinct user_id) as users')->groupBy('provider_key')->pluck('users', 'provider_key');

        $logos = app(OidcProviderLogos::class)->urls();

        return array_values(OidcProvider::query()->orderBy('sort_order')->orderBy('id')->get()->map(fn (OidcProvider $p) => [
            'id' => (int) $p->getKey(),
            'slug' => $p->slug,
            'display_name' => $p->display_name,
            'issuer' => $p->issuer,
            'client_id' => $p->client_id,
            'has_secret' => $p->client_secret !== null && $p->client_secret !== '',
            'scopes' => $p->scopes,
            'enabled' => $p->enabled,
            'mfa_trust' => $p->mfa_trust->value,
            'max_age' => $p->max_age,
            'sort_order' => $p->sort_order,
            'auto_link_by_verified_email' => $p->auto_link_by_verified_email,
            'logo' => $logos[(int) $p->getKey()] ?? null,
            'version' => self::version($p),
            'users' => (int) ($counts[$p->key()] ?? 0),
            'callback_url' => OidcLoginController::redirectUri($p),
        ])->all());
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?OidcProvider $existing): array
    {
        $valid = $request->validate([
            'slug' => ['required', 'string', 'regex:/\A'.self::SLUG_PATTERN.'\z/', Rule::unique('oidc_providers', 'slug')->ignore($existing?->getKey())],
            'display_name' => ['required', 'string', 'max:80'],
            'issuer' => ['required', 'string', 'max:2048'],
            'client_id' => ['required', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:1024'],
            'scopes' => ['nullable', 'string', 'max:255', 'regex:/\A[A-Za-z0-9_:.\-\/ ]*\z/'],
            'enabled' => ['required', 'boolean'],
            'mfa_trust' => ['required', 'string', Rule::in(array_map(fn (UpstreamMfaTrust $t) => $t->value, UpstreamMfaTrust::availableFor(LoginMethod::Oidc)))],
            'max_age' => ['required', 'integer', 'min:60', 'max:86400'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000'],
            'auto_link_by_verified_email' => ['required', 'boolean'],
        ]);

        try {
            $this->policy->checkSyntax((string) $valid['issuer']);
        } catch (ProviderAddressRefused $refused) {
            throw ValidationException::withMessages(['issuer' => __('oidc.issuer.'.$refused->reason)]);
        }

        $data = array_intersect_key($valid, array_flip(self::FIELDS));
        $data['scopes'] = trim((string) ($valid['scopes'] ?? '')) === '' ? 'openid email profile' : trim((string) $valid['scopes']);
        $secret = $valid['client_secret'] ?? null;
        if (is_string($secret) && $secret !== '') {
            $data['client_secret'] = $secret;
        } elseif ($existing === null) {
            throw ValidationException::withMessages(['client_secret' => __('validation.required', ['attribute' => __('oidc.field.client_secret')])]);
        }

        return $data;
    }
}
