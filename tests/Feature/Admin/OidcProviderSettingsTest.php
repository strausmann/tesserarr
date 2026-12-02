<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\Identity;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcProvider;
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
});

it('adds a provider and shows it without its secret', function () {
    config(['app.url' => 'https://tesserarr.example.org']);
    $this->post(route('settings.oidc.store'), oidcForm(['auto_link_by_verified_email' => true, 'logo_url' => 'https://cdn.example.org/l.svg']))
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
    $this->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();

    $this->put(route('settings.oidc.update', $provider), oidcForm(['client_secret' => '', 'display_name' => 'Renamed', 'enabled' => false]))
        ->assertSessionHasNoErrors();

    expect($provider->fresh()?->client_secret)->toBe('synthetic-client-secret')
        ->and($provider->fresh()?->display_name)->toBe('Renamed')
        ->and(AuditEntry::query()->where('action', AuditAction::OidcProviderChanged->value)->sole()->context)
        ->toBe(['changed' => ['display_name', 'enabled']]);

    $this->put(route('settings.oidc.update', $provider), oidcForm(['client_secret' => 'a-new-synthetic-secret']))->assertSessionHasNoErrors();
    expect($provider->fresh()?->client_secret)->toBe('a-new-synthetic-secret');
});

it('requires a secret for a new provider', function () {
    $this->post(route('settings.oidc.store'), oidcForm(['client_secret' => '']))->assertSessionHasErrors('client_secret');
    expect(OidcProvider::query()->count())->toBe(0);
});

it('refuses an issuer that is no https address outside the own network', function (string $issuer) {
    $this->post(route('settings.oidc.store'), oidcForm(['issuer' => $issuer]))->assertSessionHasErrors('issuer');
})->with(['http://auth.example.org/', 'https://'.implode('.', [10, 0, 0, 5]).'/', 'https://[::1]/', 'https://user:pw@auth.example.org/', 'not a url']);

it('refuses an invalid slug, a taken slug, a logo without https and an unknown trust value', function () {
    $this->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();

    $this->post(route('settings.oidc.store'), oidcForm())->assertSessionHasErrors('slug');
    $this->post(route('settings.oidc.store'), oidcForm(['slug' => 'Has Space']))->assertSessionHasErrors('slug');
    $this->post(route('settings.oidc.store'), oidcForm(['slug' => 'logo', 'logo_url' => 'http://cdn.example.org/l.svg']))->assertSessionHasErrors('logo_url');
    $this->post(route('settings.oidc.store'), oidcForm(['slug' => 'trust', 'mfa_trust' => 'always']))->assertSessionHasErrors('mfa_trust');
    $this->post(route('settings.oidc.store'), oidcForm(['slug' => 'age', 'max_age' => 5]))->assertSessionHasErrors('max_age');
});

it('removes a provider with its identities and logs how many', function () {
    $this->post(route('settings.oidc.store'), oidcForm())->assertSessionHasNoErrors();
    $provider = OidcProvider::query()->sole();
    $friend = User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($friend, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'sub-1'), AttachReason::Invited);
    app(IdentityLinker::class)->attach($friend, new IdentityClaim(LoginMethod::Oidc, 'oidc:999', 'sub-1'), AttachReason::Invited);

    $this->delete(route('settings.oidc.destroy', $provider))->assertRedirect();

    expect(OidcProvider::query()->count())->toBe(0)
        ->and(Identity::query()->pluck('provider_key')->all())->toBe(['oidc:999'])
        ->and(AuditEntry::query()->where('action', AuditAction::OidcProviderDeleted->value)->sole()->context)
        ->toBe(['provider' => $provider->id, 'identities' => 1]);
});

it('lets only accounts with login_methods.manage change providers', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();
    $this->actingAs($friend)->post(route('settings.oidc.store'), oidcForm())->assertForbidden();
    expect(OidcProvider::query()->count())->toBe(0);
});
