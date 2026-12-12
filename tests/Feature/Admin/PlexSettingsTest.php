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
| The Plex part of the sign-in settings (task 14, Settings-Auth.dc.html):
| `login_methods.manage`; switching Plex on and any change of its trust need
| a fresh second factor, switching it off does not; "trust if proven" is
| never offered (Plex sends no `amr`).
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->actingAs($this->operator);
    $this->proved = fn () => $this->withSession(confirmedFor($this->operator, SecurityAction::PlexSignIn));
    $this->methods = fn () => app(LoginMethodSettings::class);
});

it('shows the switch and the two trust settings Plex offers', function () {
    $this->get(route('settings.sign-in.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('plex.enabled', false)
        ->where('plex.mfa_trust', 'require_own')
        ->where('plex.options', ['require_own', 'trust']));
});

it('switches Plex on with a fresh second factor', function () {
    ($this->proved)()->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertSessionHasNoErrors();

    expect(($this->methods)()->enabled(LoginMethod::Plex))->toBeTrue()
        ->and(AuditEntry::query()->where('action', AuditAction::SettingChanged->value)->sole()->context)
        ->toBe(['key' => 'login.plex.enabled', 'value' => true]);
});

it('refuses to switch Plex on without a fresh second factor', function () {
    $this->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])
        ->assertSessionHasErrors(['confirmation' => __('confirmation.required')]);

    expect(($this->methods)()->enabled(LoginMethod::Plex))->toBeFalse();
});

it('refuses a proof meant for another change', function () {
    $this->withSession(confirmedFor($this->operator, SecurityAction::OidcProvider))
        ->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])
        ->assertSessionHasErrors('confirmation');

    expect(($this->methods)()->enabled(LoginMethod::Plex))->toBeFalse();
});

it('changes the trust only with a fresh second factor, in either direction', function () {
    ($this->proved)()->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'trust'])->assertSessionHasNoErrors();
    expect(($this->methods)()->mfaTrust(LoginMethod::Plex))->toBe(UpstreamMfaTrust::TrustUpstream);

    $this->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertSessionHasErrors('confirmation');
    expect(($this->methods)()->mfaTrust(LoginMethod::Plex))->toBe(UpstreamMfaTrust::TrustUpstream);

    ($this->proved)()->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertSessionHasNoErrors();
    expect(($this->methods)()->mfaTrust(LoginMethod::Plex))->toBe(UpstreamMfaTrust::RequireOwnFactor);
});

it('switches Plex off without a proof, the trust staying as it was', function () {
    ($this->proved)()->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'trust'])->assertSessionHasNoErrors();

    $this->put(route('settings.plex.update'), ['enabled' => false, 'mfa_trust' => 'trust'])->assertSessionHasNoErrors();

    expect(($this->methods)()->enabled(LoginMethod::Plex))->toBeFalse()
        ->and(($this->methods)()->mfaTrust(LoginMethod::Plex))->toBe(UpstreamMfaTrust::TrustUpstream);
});

it('uses up the proof with one change', function () {
    ($this->proved)()->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertSessionHasNoErrors();

    $this->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'trust'])->assertSessionHasErrors('confirmation');
});

it('refuses "trust if proven", which Plex has nothing to prove with', function () {
    ($this->proved)()->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'trust_if_proven'])
        ->assertSessionHasErrors('mfa_trust');

    expect(($this->methods)()->enabled(LoginMethod::Plex))->toBeFalse();
});

it('is for accounts with the permission only', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();

    $this->actingAs($friend)->withSession(confirmedFor($friend, SecurityAction::PlexSignIn))
        ->put(route('settings.plex.update'), ['enabled' => true, 'mfa_trust' => 'require_own'])->assertForbidden();

    expect(($this->methods)()->enabled(LoginMethod::Plex))->toBeFalse();
});
