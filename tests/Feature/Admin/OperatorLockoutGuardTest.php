<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LastLoginMethodProtected;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodGuard;
use App\Identity\Oidc\OidcProvider;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;

/*
| The operator paths that take a sign-in method away from accounts (#222, ADR-0025): deleting a provider, switching a
| provider off, switching Plex or the header sign-in off. Each is refused while an account would lose its last
| usable way in; the answer names how many. "Usable" is LoginMethodGuard::methods(), the same count the account's own
| removals use.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->actingAs($this->operator);
    $this->proved = fn () => $this->withSession(confirmedFor($this->operator, SecurityAction::OidcProvider));
    $this->provider = oidcProvider('home');
});

/** An account whose only way in is an identity at $provider (no password). */
function lockoutOnlyWayIn(OidcProvider $provider, string $subject): User
{
    $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), $subject), AttachReason::Invited);

    return $user;
}

function lockoutGivePasskey(User $user): void
{
    $user->passkeys()->forceCreate(['user_id' => $user->id, 'name' => 'Phone', 'credential_id' => 'phone-'.$user->id, 'credential' => []]);
}

function lockoutOidcPayload(OidcProvider $provider, array $over = []): array
{
    $provider = $provider->fresh();

    return array_merge([
        'slug' => $provider->slug, 'display_name' => $provider->display_name, 'issuer' => $provider->issuer, 'client_id' => $provider->client_id,
        'client_secret' => '', 'scopes' => $provider->scopes, 'enabled' => $provider->enabled, 'mfa_trust' => $provider->mfa_trust->value,
        'max_age' => $provider->max_age, 'sort_order' => $provider->sort_order, 'auto_link_by_verified_email' => (bool) $provider->auto_link_by_verified_email,
    ], $over);
}

it('refuses to delete a provider while accounts would lose their last way in, and names how many', function () {
    lockoutOnlyWayIn($this->provider, 'sub-a');
    lockoutOnlyWayIn($this->provider, 'sub-b');
    $with = lockoutOnlyWayIn($this->provider, 'sub-c');
    $with->forceFill(['password' => bcrypt('password')])->save();

    ($this->proved)()->delete(route('settings.oidc.destroy', $this->provider))
        ->assertRedirect()->assertSessionHasErrors(['provider' => __('signin_settings.in_use', ['count' => 2])]);

    expect(OidcProvider::query()->count())->toBe(1)
        ->and(Identity::query()->count())->toBe(3)
        ->and(AuditEntry::query()->where('action', AuditAction::OidcProviderDeleted->value)->where('outcome', AuditOutcome::Denied)->sole()->context)
        ->toEqual(['provider' => $this->provider->id, 'affected' => 2])
        ->and(AuditEntry::query()->where('action', AuditAction::OidcProviderDeleted->value)->where('outcome', '!=', AuditOutcome::Denied)->exists())->toBeFalse();
});

it('answers an API-style request with 422, an error code and the number', function () {
    lockoutOnlyWayIn($this->provider, 'sub-a');

    ($this->proved)()->deleteJson(route('settings.oidc.destroy', $this->provider))
        ->assertStatus(422)
        ->assertJson(['error' => 'login_method_in_use', 'affected' => 1, 'message' => __('signin_settings.in_use', ['count' => 1])]);

    expect(OidcProvider::query()->count())->toBe(1);
});

it('deletes the provider when every account keeps another usable way in', function () {
    $password = lockoutOnlyWayIn($this->provider, 'sub-a');
    $password->forceFill(['password' => bcrypt('password')])->save();
    $passkey = lockoutOnlyWayIn($this->provider, 'sub-b');
    lockoutGivePasskey($passkey);
    $second = oidcProvider('second');
    $both = lockoutOnlyWayIn($this->provider, 'sub-c');
    app(IdentityLinker::class)->attach($both, new IdentityClaim(LoginMethod::Oidc, $second->key(), 'sub-c2'), AttachReason::Invited);

    ($this->proved)()->delete(route('settings.oidc.destroy', $this->provider))->assertRedirect()->assertSessionHasNoErrors();

    expect(OidcProvider::query()->pluck('slug')->all())->toBe(['second'])
        ->and(Identity::query()->count())->toBe(1);
});

it('counts "usable" as the account guard does: a passkey while passkeys are switched off is no way in', function () {
    $user = lockoutOnlyWayIn($this->provider, 'sub-a');
    lockoutGivePasskey($user);
    app(Settings::class)->set('login.passkey.enabled', false, Actor::cli('test'));

    ($this->proved)()->delete(route('settings.oidc.destroy', $this->provider))
        ->assertSessionHasErrors(['provider' => __('signin_settings.in_use', ['count' => 1])]);

    expect(OidcProvider::query()->count())->toBe(1);
});

it('does not count an account whose way in through the provider did not work anyway', function () {
    lockoutOnlyWayIn($this->provider, 'sub-a');
    $this->provider->forceFill(['enabled' => false])->save();

    ($this->proved)()->delete(route('settings.oidc.destroy', $this->provider))->assertRedirect()->assertSessionHasNoErrors();

    expect(OidcProvider::query()->count())->toBe(0);
});

it('does not count a locked account: it cannot sign in, and unlocking it is an operator act', function () {
    $locked = lockoutOnlyWayIn($this->provider, 'sub-a');
    $locked->forceFill(['locked_at' => now()])->save();

    ($this->proved)()->delete(route('settings.oidc.destroy', $this->provider))->assertRedirect()->assertSessionHasNoErrors();

    expect(OidcProvider::query()->count())->toBe(0);
});

it('lets the second provider go once the first is gone, then refuses the last one', function () {
    $second = oidcProvider('second');
    $user = lockoutOnlyWayIn($this->provider, 'sub-a');
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $second->key(), 'sub-a2'), AttachReason::Invited);

    ($this->proved)()->delete(route('settings.oidc.destroy', $this->provider))->assertSessionHasNoErrors();
    ($this->proved)()->delete(route('settings.oidc.destroy', $second))->assertSessionHasErrors(['provider' => __('signin_settings.in_use', ['count' => 1])]);

    expect(OidcProvider::query()->pluck('slug')->all())->toBe(['second']);
});

it('refuses to switch a provider off while accounts depend on it, and lets other changes through', function () {
    lockoutOnlyWayIn($this->provider, 'sub-a');
    lockoutOnlyWayIn($this->provider, 'sub-b');

    $this->put(route('settings.oidc.update', $this->provider), lockoutOidcPayload($this->provider, ['enabled' => false]))
        ->assertRedirect()->assertSessionHasErrors(['enabled' => __('signin_settings.in_use', ['count' => 2])]);
    expect($this->provider->fresh()->enabled)->toBeTrue();

    // Nothing is lost by a new name, order or scope: not refused.
    $this->put(route('settings.oidc.update', $this->provider), lockoutOidcPayload($this->provider, ['display_name' => 'Renamed', 'sort_order' => 5]))
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($this->provider->fresh()->display_name)->toBe('Renamed');
});

it('switches a provider off when everyone has another way, and on again whatever the count', function () {
    $user = lockoutOnlyWayIn($this->provider, 'sub-a');
    $user->forceFill(['password' => bcrypt('password')])->save();

    $this->put(route('settings.oidc.update', $this->provider), lockoutOidcPayload($this->provider, ['enabled' => false]))->assertSessionHasNoErrors();
    expect($this->provider->fresh()->enabled)->toBeFalse();

    $user->forceFill(['password' => null])->save();
    $this->put(route('settings.oidc.update', $this->provider), lockoutOidcPayload($this->provider, ['enabled' => true]))->assertSessionHasNoErrors();
    expect($this->provider->fresh()->enabled)->toBeTrue();
});

it('refuses to switch Plex off while an account depends on it', function () {
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    plexAccount(4711)->forceFill(['password' => null])->save();

    $this->put(route('settings.plex.update'), ['enabled' => false, 'mfa_trust' => 'require_own'])
        ->assertRedirect()->assertSessionHasErrors(['enabled' => __('signin_settings.in_use', ['count' => 1])]);

    expect(app(Settings::class)->get('login.plex.enabled'))->toBeTrue();

    DB::table('users')->update(['password' => bcrypt('password')]);
    $this->put(route('settings.plex.update'), ['enabled' => false, 'mfa_trust' => 'require_own'])->assertSessionHasNoErrors();
    expect(app(Settings::class)->get('login.plex.enabled'))->toBeFalse();
});

it('refuses to switch the header sign-in off while an account depends on it', function () {
    enableHeaderAuth();
    headerAccount('subject-1')->forceFill(['password' => null])->save();

    $this->put(route('settings.header.update'), ['enabled' => false, 'mfa_trust' => 'require_own'])
        ->assertRedirect()->assertSessionHasErrors(['enabled' => __('signin_settings.in_use', ['count' => 1])]);

    expect(app(Settings::class)->get('login.header.enabled'))->toBeTrue();
});

it('changes the trust of Plex without asking about accounts when the switch stays', function () {
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    plexAccount(4711)->forceFill(['password' => null])->save();

    $this->withSession(confirmedFor($this->operator, SecurityAction::PlexSignIn))
        ->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'trust'])->assertSessionHasNoErrors();

    expect(app(Settings::class)->get('login.plex.mfa_trust'))->toBe('trust');
});

// I1: the row `passkey/local` made at a passkey redemption is no way in; without the passkey the account depends on the provider.
it('counts an account with only a leftover local row and the provider as depending on the provider', function () {
    $user = lockoutOnlyWayIn($this->provider, 'sub-a');
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Passkey, 'local', (string) $user->id), AttachReason::Invited);

    ($this->proved)()->delete(route('settings.oidc.destroy', $this->provider))
        ->assertSessionHasErrors(['provider' => __('signin_settings.in_use', ['count' => 1])]);
});

// The set-based count and methods() are one definition: whatever mix of ways the accounts have, the number the
// operator is told is the number of accounts with methods() == 0 afterwards.
it('names exactly the accounts that methods() leaves at zero, in every mix of ways', function () {
    $second = oidcProvider('second');
    $off = oidcProvider('off', ['enabled' => false]);
    $accounts = [
        'only' => lockoutOnlyWayIn($this->provider, 'm-1'),
        'password' => lockoutOnlyWayIn($this->provider, 'm-2'),
        'passkey' => lockoutOnlyWayIn($this->provider, 'm-3'),
        'two' => lockoutOnlyWayIn($this->provider, 'm-4'),
        'dead' => lockoutOnlyWayIn($this->provider, 'm-5'),
        'locked' => lockoutOnlyWayIn($this->provider, 'm-6'),
    ];
    $accounts['password']->forceFill(['password' => bcrypt('password')])->save();
    lockoutGivePasskey($accounts['passkey']);
    app(IdentityLinker::class)->attach($accounts['two'], new IdentityClaim(LoginMethod::Oidc, $second->key(), 'm-4b'), AttachReason::Invited);
    app(IdentityLinker::class)->attach($accounts['dead'], new IdentityClaim(LoginMethod::Oidc, $off->key(), 'm-5b'), AttachReason::Invited);
    $accounts['locked']->forceFill(['locked_at' => now()])->save();

    ($this->proved)()->deleteJson(route('settings.oidc.destroy', $this->provider))
        ->assertStatus(422)->assertJson(['affected' => 2]);

    // 'only' and 'dead' (its second provider is switched off): nothing else works for them.
    expect(OidcProvider::query()->count())->toBe(3);
});

// M1: a dead entry may go when the count of usable ways does not fall.
it('lets an account with no usable way remove a dead entry, but not a usable one that is its last', function () {
    $off = oidcProvider('off', ['enabled' => false]);
    $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
    $dead = app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $off->key(), 'dead-1'), AttachReason::Invited);
    expect(app(LoginMethodGuard::class)->methods($user))->toBe(0);

    app(LoginMethodGuard::class)->assertKeepsOne($user, fn () => $dead->delete());

    expect(Identity::query()->where('user_id', $user->id)->count())->toBe(0);

    $live = lockoutOnlyWayIn($this->provider, 'live-1');
    expect(fn () => app(LoginMethodGuard::class)->assertKeepsOne($live, fn () => Identity::query()->where('user_id', $live->id)->delete()))
        ->toThrow(LastLoginMethodProtected::class);
});
