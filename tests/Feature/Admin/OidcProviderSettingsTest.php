<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Roles;
use App\Http\Controllers\Admin\OidcProviderController;
use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcProvider;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The OIDC providers of the sign-in settings (task 13, Settings-Auth.dc.html):
| `login_methods.manage`, the client secret write-only and encrypted, the
| issuer an https address outside the own network, every change logged
| without a secret.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->actingAs($this->operator);
    // A fresh proof for one change of a provider (SecurityAction::OidcProvider).
    $this->proved = fn () => $this->withSession(confirmedFor($this->operator, SecurityAction::OidcProvider));
});

it('adds a provider and shows it without its secret', function () {
    config(['app.url' => 'https://tesserarr.example.org']);
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm(['auto_link_by_verified_email' => true]))
        ->assertRedirect()->assertSessionHasNoErrors();

    $provider = OidcProvider::query()->sole();
    expect($provider->client_secret)->toBe('synthetic-client-secret')
        ->and(DB::table('oidc_providers')->value('client_secret'))->not->toContain('synthetic-client-secret')
        ->and($provider->toArray())->not->toHaveKey('client_secret');

    $this->get(route('settings.sign-in.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/settings/SignIn')
        ->where('oidc.0.slug', 'home')
        ->where('oidc.0.has_secret', true)
        ->where('oidc.0.auto_link_by_verified_email', true)
        ->where('oidc.0.callback_url', 'https://tesserarr.example.org/auth/oidc/home/callback')
        ->where('oidc.0.users', 0)
        ->missing('oidc.0.client_secret'));
    expect(json_encode($this->get(route('settings.sign-in.edit'))->viewData('page')))->not->toContain('synthetic-client-secret');

    $entry = AuditEntry::query()->where('action', AuditAction::OidcProviderCreated->value)->sole();
    expect(json_encode($entry->context))->not->toContain('synthetic-client-secret');
});

it('keeps the stored secret when the field stays empty and logs what changed', function () {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();

    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm(['client_secret' => '', 'display_name' => 'Renamed', 'enabled' => false]))
        ->assertSessionHasNoErrors();

    expect($provider->fresh()?->client_secret)->toBe('synthetic-client-secret')
        ->and($provider->fresh()?->display_name)->toBe('Renamed')
        ->and(AuditEntry::query()->where('action', AuditAction::OidcProviderChanged->value)->sole()->context)
        ->toBe(['changed' => ['display_name', 'enabled']]);

    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm(['client_secret' => 'a-new-synthetic-secret']))->assertSessionHasNoErrors();
    expect($provider->fresh()?->client_secret)->toBe('a-new-synthetic-secret');
});

it('requires a secret for a new provider', function () {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm(['client_secret' => '']))->assertSessionHasErrors('client_secret');
    expect(OidcProvider::query()->count())->toBe(0);
});

it('refuses an issuer that is no https address outside the own network', function (string $issuer) {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm(['issuer' => $issuer]))->assertSessionHasErrors('issuer');
})->with(['http://auth.example.org/', 'https://'.implode('.', [10, 0, 0, 5]).'/', 'https://[::1]/', 'https://user:pw@auth.example.org/', 'not a url']);

it('refuses an invalid slug, a taken slug and an unknown trust value', function () {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();

    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasErrors('slug');
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm(['slug' => 'Has Space']))->assertSessionHasErrors('slug');
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm(['slug' => 'trust', 'mfa_trust' => 'always']))->assertSessionHasErrors('mfa_trust');
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm(['slug' => 'age', 'max_age' => 5]))->assertSessionHasErrors('max_age');
});

it('removes a provider with its identities and logs how many', function () {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();
    $friend = User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($friend, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'sub-1'), AttachReason::Invited);
    app(IdentityLinker::class)->attach($friend, new IdentityClaim(LoginMethod::Oidc, 'oidc:999', 'sub-1'), AttachReason::Invited);

    ($this->proved)()->delete(route('settings.oidc.destroy', $provider))->assertRedirect()->assertSessionHasNoErrors();

    expect(OidcProvider::query()->count())->toBe(0)
        ->and(Identity::query()->pluck('provider_key')->all())->toBe(['oidc:999'])
        ->and(AuditEntry::query()->where('action', AuditAction::OidcProviderDeleted->value)->sole()->context)
        ->toBe(['provider' => $provider->id, 'identities' => 1]);
});

// Task review M6: removing a provider takes every account's way in through it.
it('removes a provider only with a fresh second factor', function () {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();
    $friend = User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($friend, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'sub-1'), AttachReason::Invited);

    $this->delete(route('settings.oidc.destroy', $provider))->assertRedirect()->assertSessionHasErrors(['confirmation' => __('confirmation.required')]);

    expect(OidcProvider::query()->count())->toBe(1)
        ->and(Identity::query()->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', AuditAction::OidcProviderDeleted->value)->exists())->toBeFalse();
});

it('lets only accounts with login_methods.manage change providers', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();
    $this->actingAs($friend)->post(route('settings.oidc.store'), oidcForm())->assertForbidden();
    expect(OidcProvider::query()->count())->toBe(0);
});

it('refuses to change issuer or client of a provider that has identities', function (string $field, string $value) {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();
    $friend = User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($friend, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'sub-1'), AttachReason::Invited);

    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm([$field => $value, 'client_secret' => '']))
        ->assertSessionHasErrors('issuer');

    expect($provider->fresh()?->{$field})->not->toBe($value);
})->with([
    ['issuer', 'https://other-idp.example.net/'],
    ['client_id', 'another-client'],
]);

it('lets issuer and client change while no account is connected', function () {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();

    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm(['issuer' => 'https://other-idp.example.net/', 'client_secret' => 'a-new-synthetic-secret']))
        ->assertSessionHasNoErrors();

    expect($provider->fresh()?->issuer)->toBe('https://other-idp.example.net/');
});

it('refuses adding a provider and changing its security settings without a fresh proof', function (string $field, mixed $value) {
    $this->post(route('settings.oidc.store'), oidcForm())->assertSessionHasErrors('confirmation');
    expect(OidcProvider::query()->count())->toBe(0);

    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();
    $before = $provider->fresh()?->getAttribute($field);

    $this->put(route('settings.oidc.update', $provider), oidcForm([$field => $value, 'client_secret' => '']))->assertSessionHasErrors('confirmation');
    expect($provider->fresh()?->getAttribute($field))->toEqual($before);

    // The proof is for one change.
    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm([$field => $value, 'client_secret' => 'a-new-synthetic-secret']))->assertSessionHasNoErrors();
})->with([
    ['issuer', 'https://other-idp.example.net/'],
    ['client_id', 'another-client'],
    ['mfa_trust', 'trust'],
    ['max_age', 900],
    ['auto_link_by_verified_email', true],
]);

it('changes name, order and the switch without a proof', function () {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();

    $this->put(route('settings.oidc.update', $provider), oidcForm(['display_name' => 'New', 'sort_order' => 3, 'enabled' => false, 'client_secret' => '']))
        ->assertSessionHasNoErrors();

    expect($provider->fresh()?->display_name)->toBe('New');
});

it('logs each security setting with its old and new value', function () {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();

    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm([
        'issuer' => 'https://other-idp.example.net/', 'mfa_trust' => 'trust_if_proven', 'max_age' => 600, 'auto_link_by_verified_email' => true, 'client_secret' => 'a-new-synthetic-secret',
    ]))->assertSessionHasNoErrors();

    $entries = AuditEntry::query()->where('action', AuditAction::OidcProviderSecurityChanged->value)->where('id', '>', AuditEntry::query()->where('action', AuditAction::OidcProviderChanged->value)->min('id') - 1)
        ->orderBy('id')->get()->map(fn (AuditEntry $e) => $e->context)->filter(fn (array $c) => $c['from'] !== null)->values()->all();
    expect($entries)->toEqual([
        ['field' => 'issuer', 'from' => 'https://auth.example.org/application/o/tesserarr/', 'to' => 'https://other-idp.example.net/'],
        ['field' => 'mfa_trust', 'from' => 'require_own', 'to' => 'trust_if_proven'],
        ['field' => 'max_age', 'from' => 300, 'to' => 600],
        ['field' => 'auto_link_by_verified_email', 'from' => false, 'to' => true],
    ]);
    expect(json_encode(AuditEntry::query()->get()->pluck('context')))->not->toContain('synthetic-client-secret');
});

it('never flashes the client secret into the session when the form is refused (Codex review)', function () {
    ($this->proved)()->post(route('settings.oidc.store'), oidcForm(['slug' => 'Not Valid', 'client_secret' => 'flash-me-not-secret']))
        ->assertSessionHasErrors('slug');

    expect(session()->getOldInput('client_secret'))->toBeNull()
        ->and(session()->getOldInput('display_name'))->toBe('Home sign-in')
        ->and(json_encode(session()->all()))->not->toContain('flash-me-not-secret');
});

/**
 * Another operator writes the provider after a request has read it and before it locks it: $values, or with null the
 * row is gone.
 *
 * @param  array<string, mixed>|null  $values
 */
function writtenMeanwhile(OidcProvider $provider, ?array $values): void
{
    $done = false;
    OidcProvider::retrieved(function (OidcProvider $read) use (&$done, $provider, $values): void {
        if ($done || ! $read->is($provider)) {
            return;
        }
        $done = true;
        $row = DB::table('oidc_providers')->where('id', $provider->getKey());
        $values === null ? $row->delete() : $row->update($values);
    });
}

it('refuses to delete a provider that was switched on after the request had read it', function () {
    $provider = oidcProvider('home', ['enabled' => false]);
    $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'only-way'), AttachReason::Invited);
    writtenMeanwhile($provider, ['enabled' => true]);

    ($this->proved)()->delete(route('settings.oidc.destroy', $provider))
        ->assertSessionHasErrors(['provider' => __('signin_settings.in_use', ['count' => 1])]);

    expect($provider->fresh()?->enabled)->toBeTrue()
        ->and($user->identities()->count())->toBe(1);
});

it('saves nothing over a change another operator made after the request had read the provider', function () {
    $provider = oidcProvider('home');
    writtenMeanwhile($provider, ['issuer' => 'https://other-idp.example.net/']);

    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm(['client_secret' => 'a-new-synthetic-secret']))
        ->assertSessionHasErrors(['enabled' => __('oidc.changed_meanwhile')]);

    expect($provider->fresh()?->client_secret)->toBe('synthetic-client-secret')
        ->and(AuditEntry::query()->where('action', AuditAction::OidcProviderChanged->value)->exists())->toBeFalse();
});

it('answers not found for a provider that is gone by the time it is locked', function (string $verb, string $route) {
    $provider = oidcProvider('home');
    writtenMeanwhile($provider, null);

    ($this->proved)()->{$verb}(route($route, $provider), oidcForm(['client_secret' => 'a-new-synthetic-secret']))->assertNotFound();
})->with([
    'saving' => ['put', 'settings.oidc.update'],
    'deleting' => ['delete', 'settings.oidc.destroy'],
]);

/* A tab that was left open sends the state it showed (`version`); the row read by the same request says nothing about it. */
function shownVersion(string $slug = 'home'): string
{
    $rows = collect(OidcProviderController::listing())->keyBy('slug');

    return (string) $rows[$slug]['version'];
}

it('refuses a change made from a state of the provider that is no longer stored', function (array $meanwhile) {
    $provider = oidcProvider('home');
    $shown = shownVersion();
    OidcProvider::query()->findOrFail($provider->getKey())->forceFill($meanwhile)->save();

    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm(['display_name' => 'From the old tab', 'version' => $shown]))
        ->assertSessionHasErrors(['enabled' => __('oidc.changed_meanwhile')]);

    expect($provider->fresh()?->display_name)->not->toBe('From the old tab')
        ->and(AuditEntry::query()->where('action', AuditAction::OidcProviderChanged->value)->exists())->toBeFalse()
        ->and(session('confirmation.proofs'))->not->toBeEmpty();
})->with([
    'its trust' => [['mfa_trust' => 'trust']],
    'its switch' => [['enabled' => false]],
    'its secret' => [['client_secret' => 'another-synthetic-secret']],
]);

it('saves a change made from the stored state, and one that names no state', function () {
    $provider = oidcProvider('home');

    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm(['display_name' => 'Current tab', 'version' => shownVersion()]))->assertSessionHasNoErrors();
    expect($provider->fresh()?->display_name)->toBe('Current tab');

    ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm(['display_name' => 'No state named']))->assertSessionHasNoErrors();
    expect($provider->fresh()?->display_name)->toBe('No state named');
});

it('gives the settings page a state per provider that tells nothing about the secret', function () {
    oidcProvider('home');
    $first = shownVersion();
    $raw = (string) DB::table('oidc_providers')->value('client_secret');

    expect($first)->toMatch('/\A[0-9a-f]{64}\z/')->not->toBe(hash('sha256', $raw))
        ->and(shownVersion())->toBe($first);
    $this->get(route('settings.sign-in.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('oidc.0.version', $first));
});

it('names the state its change left, which the next change is accepted with', function () {
    $provider = oidcProvider('home');

    // A number as the form sends it: the state is the stored one, not the one of the request.
    $answer = ($this->proved)()->put(route('settings.oidc.update', $provider), oidcForm(['max_age' => '900', 'version' => shownVersion()]));
    $answer->assertSessionHasNoErrors()->assertInertiaFlash('oidc_version', shownVersion());
});
