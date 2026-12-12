<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Identity\LoginMethod;
use App\Mfa\MfaEvidence;
use App\Mfa\MfaPolicy;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamMfaTrust;
use App\Models\User;
use App\Settings\Settings;
use Carbon\CarbonImmutable;

it('requires mfa for a custom role with exactly one administrative permission', function (Permission $permission) {
    everybodyNeedsMfa(false);

    expect(app(MfaPolicy::class)->requiredFor(accountWithCustomRole($permission)))->toBeTrue();
})->with(fn () => array_map(fn (Permission $p) => [$p], Permission::administrative()));

it('requires mfa for an operator even when the global switch is off', function () {
    everybodyNeedsMfa(false);

    expect(app(MfaPolicy::class)->requiredFor(User::factory()->operator()->create()))->toBeTrue();
});

it('does not require mfa for a plain user when the global switch is off', function () {
    everybodyNeedsMfa(false);
    $plain = User::factory()->withRole(Roles::USER)->create();

    expect(app(MfaPolicy::class)->requiredFor($plain))->toBeFalse()
        // The plain permissions alone (catalog.browse, tokens.manage_own) are no administrative ones.
        ->and(app(MfaPolicy::class)->requiredFor(accountWithCustomRole(Permission::CatalogBrowse, Permission::TokensManageOwn)))->toBeFalse();
});

it('requires mfa for a plain user once the global switch is on', function () {
    everybodyNeedsMfa(true);

    expect(app(MfaPolicy::class)->requiredFor(User::factory()->withRole(Roles::USER)->create()))->toBeTrue();
});

it('satisfies mfa with a user-verified passkey alone', function () {
    $user = User::factory()->operator()->create();

    expect(app(MfaPolicy::class)->isSatisfied($user, SessionAuthContext::passkey($user)))->toBeTrue()
        // A passkey sign-in without user verification is no second factor.
        ->and(app(MfaPolicy::class)->isSatisfied($user, new SessionAuthContext((int) $user->id, LoginMethod::Passkey)))->toBeFalse();
});

it('does not satisfy mfa with a password session alone when mfa is required', function () {
    $user = User::factory()->operator()->withTwoFactor()->create();
    $policy = app(MfaPolicy::class);

    expect($policy->requiredFor($user))->toBeTrue()
        ->and($policy->isSatisfied($user, SessionAuthContext::password($user)))->toBeFalse()
        ->and($policy->isSatisfied($user, null))->toBeFalse()
        ->and($policy->isSatisfied($user, SessionAuthContext::password($user)->withSecondFactor()))->toBeTrue();
});

it('counts no context of another account', function () {
    [$a, $b] = User::factory()->operator()->count(2)->create()->all();

    expect(app(MfaPolicy::class)->isSatisfied($a, SessionAuthContext::passkey($b)))->toBeFalse();
});

it('follows the trust rule of an upstream sign-in method', function (LoginMethod $method, UpstreamMfaTrust $trust, MfaEvidence $evidence, bool $satisfied) {
    $user = User::factory()->create();
    // OIDC per provider (its row, task 13), the other methods in app_settings.
    $providerKey = $method === LoginMethod::Oidc ? oidcProvider(attributes: ['mfa_trust' => $trust])->key() : null;
    if ($method !== LoginMethod::Oidc) {
        app(Settings::class)->set('login.'.$method->value.'.mfa_trust', $trust->value, Actor::cli('test'));
    }
    $context = new SessionAuthContext((int) $user->id, $method, upstreamEvidence: $evidence, providerKey: $providerKey);

    expect(app(MfaPolicy::class)->isSatisfied($user, $context))->toBe($satisfied);
})->with([
    'oidc trusts' => [LoginMethod::Oidc, UpstreamMfaTrust::TrustUpstream, MfaEvidence::NotProven, true],
    'oidc trusts when proven, proven' => [LoginMethod::Oidc, UpstreamMfaTrust::TrustIfProven, MfaEvidence::Proven, true],
    'oidc trusts when proven, stale' => [LoginMethod::Oidc, UpstreamMfaTrust::TrustIfProven, MfaEvidence::Stale, false],
    'oidc trusts when proven, not proven' => [LoginMethod::Oidc, UpstreamMfaTrust::TrustIfProven, MfaEvidence::NotProven, false],
    'oidc own factor' => [LoginMethod::Oidc, UpstreamMfaTrust::RequireOwnFactor, MfaEvidence::Proven, false],
    'plex trusts' => [LoginMethod::Plex, UpstreamMfaTrust::TrustUpstream, MfaEvidence::NotProven, true],
    // Plex and the header carry no amr: "trust if proven" never holds for them.
    'plex trusts when proven' => [LoginMethod::Plex, UpstreamMfaTrust::TrustIfProven, MfaEvidence::Proven, false],
    'header trusts' => [LoginMethod::Header, UpstreamMfaTrust::TrustUpstream, MfaEvidence::NotProven, true],
    'header own factor' => [LoginMethod::Header, UpstreamMfaTrust::RequireOwnFactor, MfaEvidence::NotProven, false],
    // The password is no upstream sign-in: a trust setting for it counts for nothing.
    'password trusts' => [LoginMethod::Password, UpstreamMfaTrust::TrustUpstream, MfaEvidence::Proven, false],
]);

it('keeps the sign-in context in the session for its own account only', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $session = app('session.store');
    $at = CarbonImmutable::now()->startOfSecond();
    (new SessionAuthContext((int) $user->id, LoginMethod::Oidc, $at, false, MfaEvidence::Stale, 'authentik'))->store($session);

    $read = SessionAuthContext::of($session, $user);
    expect($read)->not->toBeNull()
        ->and($read?->method)->toBe(LoginMethod::Oidc)
        ->and($read?->secondFactorAt?->getTimestamp())->toBe($at->getTimestamp())
        ->and($read?->upstreamEvidence)->toBe(MfaEvidence::Stale)
        ->and($read?->providerKey)->toBe('authentik')
        ->and(SessionAuthContext::of($session, $other))->toBeNull();

    $session->put(SessionAuthContext::SESSION_KEY, ['user' => $user->id, 'method' => 'password', 'upstream' => 'Forged']);
    expect(SessionAuthContext::of($session, $user))->toBeNull();
});

it('knows whether an account has a second factor of its own', function () {
    $policy = app(MfaPolicy::class);
    $none = User::factory()->create();
    $unconfirmed = User::factory()->create(['two_factor_secret' => encrypt('secret')]);

    expect($policy->hasSecondFactor($none))->toBeFalse()
        ->and($policy->hasSecondFactor($unconfirmed))->toBeFalse()
        ->and($policy->hasSecondFactor(User::factory()->withTwoFactor()->create()))->toBeTrue();
});

it('never lets upstream trust stand in for the own factor of an account with administrative rights', function (LoginMethod $method, UpstreamMfaTrust $trust, MfaEvidence $evidence) {
    $user = User::factory()->operator()->create();
    $providerKey = $method === LoginMethod::Oidc ? oidcProvider(attributes: ['mfa_trust' => $trust])->key() : null;
    if ($method !== LoginMethod::Oidc) {
        app(Settings::class)->set('login.'.$method->value.'.mfa_trust', $trust->value, Actor::cli('test'));
    }
    $context = new SessionAuthContext((int) $user->id, $method, upstreamEvidence: $evidence, providerKey: $providerKey);

    expect(app(MfaPolicy::class)->isSatisfied($user, $context))->toBeFalse();

    // Their own factor, proven in this session, still counts.
    $own = new SessionAuthContext((int) $user->id, $method, upstreamEvidence: $evidence, providerKey: $providerKey, secondFactorAt: CarbonImmutable::now());
    expect(app(MfaPolicy::class)->isSatisfied($user, $own))->toBeTrue();
})->with([
    'plex trust' => [LoginMethod::Plex, UpstreamMfaTrust::TrustUpstream, MfaEvidence::NotProven],
    'header trust' => [LoginMethod::Header, UpstreamMfaTrust::TrustUpstream, MfaEvidence::NotProven],
    'oidc trust' => [LoginMethod::Oidc, UpstreamMfaTrust::TrustUpstream, MfaEvidence::NotProven],
    'oidc trust if proven' => [LoginMethod::Oidc, UpstreamMfaTrust::TrustIfProven, MfaEvidence::Proven],
]);
