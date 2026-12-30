<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Roles;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Mfa\SecurityAction;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The header part of the sign-in settings (task 15, Settings-Auth.dc.html):
| `login_methods.manage`; switching the method on and any change of its trust
| need a fresh second factor, switching it off does not; "trust if proven" is
| never offered (a header proves nothing); the proxy settings are shown, read
| from the environment, the secret never; no secret, no switching on.
*/

beforeEach(function () {
    config(['tesserarr.header_auth' => [
        'secret' => HEADER_TEST_SECRET, 'secret_header' => null, 'proxies' => ['192.0.2.0/24'], 'preset' => 'authelia',
        // Authelia has no stable key: its header is named on purpose (ADR-0010, point 4).
        'headers' => ['subject' => 'Remote-User', 'name' => null, 'email' => null],
    ]]);
    $this->operator = User::factory()->operator()->create();
    $this->actingAs($this->operator);
    $this->proved = fn () => $this->withSession(confirmedFor($this->operator, SecurityAction::HeaderSignIn));
    $this->methods = fn () => app(LoginMethodSettings::class);
});

it('shows the switch, the two trust settings and what the environment says', function () {
    $this->get(route('settings.sign-in.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('header.enabled', false)
        ->where('header.mfa_trust', 'require_own')
        ->where('header.options', ['require_own', 'trust'])
        ->where('header.configured', true)
        ->where('header.portal', 'Authelia')
        ->where('header.subject_header', 'Remote-User')
        ->where('header.name_header', 'Remote-Name')
        ->where('header.email_header', 'Remote-Email')
        ->where('header.secret_header', 'X-Tesserarr-Header-Auth')
        ->where('header.proxies', ['192.0.2.0/24'])
        // Authelia sends no immutable identifier: the page warns.
        ->where('header.stable', false));
});

it('never sends the secret to the page', function () {
    $response = $this->get(route('settings.sign-in.edit'))->assertOk();

    expect($response->getContent())->not->toContain(HEADER_TEST_SECRET);
});

it('switches the method on with a fresh second factor', function () {
    ($this->proved)()->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertSessionHasNoErrors();

    expect(($this->methods)()->enabled(LoginMethod::Header))->toBeTrue()
        ->and(AuditEntry::query()->where('action', AuditAction::SettingChanged->value)->sole()->context)
        ->toBe(['key' => 'login.header.enabled', 'value' => true]);
});

it('refuses to switch it on without a fresh second factor', function () {
    $this->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])
        ->assertSessionHasErrors(['confirmation' => __('confirmation.required')]);

    expect(($this->methods)()->enabled(LoginMethod::Header))->toBeFalse();
});

it('refuses to switch it on while no shared secret is set', function () {
    config(['tesserarr.header_auth.secret' => '']);

    ($this->proved)()->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])
        ->assertSessionHasErrors(['enabled' => __('header.not_configured')]);

    expect(($this->methods)()->enabled(LoginMethod::Header))->toBeFalse();
});

it('refuses a proof meant for another change', function () {
    $this->withSession(confirmedFor($this->operator, SecurityAction::PlexSignIn))
        ->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])
        ->assertSessionHasErrors('confirmation');

    expect(($this->methods)()->enabled(LoginMethod::Header))->toBeFalse();
});

it('changes the trust only with a fresh second factor, in either direction', function () {
    ($this->proved)()->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'trust'])->assertSessionHasNoErrors();
    expect(($this->methods)()->mfaTrust(LoginMethod::Header))->toBe(UpstreamMfaTrust::TrustUpstream);

    $this->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertSessionHasErrors('confirmation');
    expect(($this->methods)()->mfaTrust(LoginMethod::Header))->toBe(UpstreamMfaTrust::TrustUpstream);

    ($this->proved)()->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertSessionHasNoErrors();
    expect(($this->methods)()->mfaTrust(LoginMethod::Header))->toBe(UpstreamMfaTrust::RequireOwnFactor);
});

it('switches the method off without a proof, the trust staying as it was', function () {
    ($this->proved)()->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'trust'])->assertSessionHasNoErrors();

    $this->put(route('settings.header.update'), ['enabled' => false, 'mfa_trust' => 'trust'])->assertSessionHasNoErrors();

    expect(($this->methods)()->enabled(LoginMethod::Header))->toBeFalse()
        ->and(($this->methods)()->mfaTrust(LoginMethod::Header))->toBe(UpstreamMfaTrust::TrustUpstream);
});

it('switches the method off even when the secret has gone from the environment', function () {
    ($this->proved)()->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertSessionHasNoErrors();
    config(['tesserarr.header_auth.secret' => '']);

    $this->put(route('settings.header.update'), ['enabled' => false, 'mfa_trust' => 'require_own'])->assertSessionHasNoErrors();

    expect(($this->methods)()->enabled(LoginMethod::Header))->toBeFalse();
});

it('refuses "trust if proven", which a header has nothing to prove with', function () {
    ($this->proved)()->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'trust_if_proven'])
        ->assertSessionHasErrors('mfa_trust');

    expect(($this->methods)()->enabled(LoginMethod::Header))->toBeFalse();
});

it('is for accounts with the permission only', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();

    $this->actingAs($friend)->withSession(confirmedFor($friend, SecurityAction::HeaderSignIn))
        ->put(route('settings.header.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertForbidden();

    expect(($this->methods)()->enabled(LoginMethod::Header))->toBeFalse();
});

it('shows the entry link on the sign-in page and the invitation page only while the method is on', function () {
    auth()->logout();
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('header', false));
    $this->get(route('invite.show'))->assertInertia(fn (Assert $page) => $page->where('header', false));

    enableHeaderAuth();

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('header', true));
    $this->get(route('invite.show'))->assertInertia(fn (Assert $page) => $page->where('header', true));
});
