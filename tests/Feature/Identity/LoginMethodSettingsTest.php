<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Mfa\UpstreamMfaTrust;
use App\Privacy\AccountEmailPolicy;
use App\Settings\Settings;

/*
| LoginMethodSettings (task 11, K24, K28): which sign-in methods are on, whether
| an account address may be entered, and how far a method's own second factor
| counts, read from app_settings on every call.
*/

function loginMethods(): LoginMethodSettings
{
    return app(LoginMethodSettings::class);
}

it('has password and passkey on and the provider methods off until set', function () {
    expect(loginMethods()->enabled(LoginMethod::Password))->toBeTrue()
        ->and(loginMethods()->enabled(LoginMethod::Passkey))->toBeTrue()
        ->and(loginMethods()->enabled(LoginMethod::Oidc))->toBeFalse()
        ->and(loginMethods()->enabled(LoginMethod::Plex))->toBeFalse()
        ->and(loginMethods()->enabled(LoginMethod::Header))->toBeFalse();

    app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Plex), true, Actor::console());
    app(Settings::class)->set(LoginMethodSettings::key(LoginMethod::Passkey), false, Actor::console());

    expect(loginMethods()->enabled(LoginMethod::Plex))->toBeTrue()
        ->and(loginMethods()->enabled(LoginMethod::Passkey))->toBeFalse();
});

it('allows an account address only when the operator switched it on', function () {
    expect(loginMethods()->emailAllowed())->toBeFalse();

    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::console());

    expect(loginMethods()->emailAllowed())->toBeTrue();
});

it('reads the trust in an upstream second factor per method and per oidc provider', function () {
    expect(loginMethods()->mfaTrust(LoginMethod::Plex))->toBe(UpstreamMfaTrust::RequireOwnFactor);

    app(Settings::class)->set('login.plex.mfa_trust', 'trust', Actor::console());
    app(Settings::class)->set('login.oidc.home_idp.mfa_trust', 'trust_if_proven', Actor::console());
    app(Settings::class)->set('login.header.mfa_trust', 'something-else', Actor::console());

    expect(loginMethods()->mfaTrust(LoginMethod::Plex))->toBe(UpstreamMfaTrust::TrustUpstream)
        ->and(loginMethods()->mfaTrust(LoginMethod::Oidc, 'Home-IdP'))->toBe(UpstreamMfaTrust::TrustIfProven)
        ->and(loginMethods()->mfaTrust(LoginMethod::Oidc, 'other'))->toBe(UpstreamMfaTrust::RequireOwnFactor)
        // An unknown stored value falls back to the default.
        ->and(loginMethods()->mfaTrust(LoginMethod::Header))->toBe(UpstreamMfaTrust::RequireOwnFactor)
        // A provider key that is no setting segment on its own still maps to one.
        ->and(loginMethods()->mfaTrust(LoginMethod::Oidc, '9--'))->toBe(UpstreamMfaTrust::RequireOwnFactor);
});
