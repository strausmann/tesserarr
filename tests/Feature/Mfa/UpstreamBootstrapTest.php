<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Mfa\ConfirmationProofs;
use App\Mfa\MfaEvidence;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\UpstreamBootstrap;
use App\Models\User;
use Carbon\CarbonImmutable;

/*
| Operator ruling 02.12.2026 (Spec 9.3 item 3), task 13: an account without a
| password signs in with OIDC; while it has no second factor, the fresh
| upstream sign-in of this session counts once as the proof for setting up
| the first one (ProofKind::UpstreamBootstrap). Not for an account with a
| factor, not for any other action, not when the sign-in is stale, not in
| another session.
*/

/** An account without a password, signed in with OIDC in this test's session. */
function passwordlessOidcAccount(array $claims = []): User
{
    $provider = oidcProvider();
    $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 'subject-1'), AttachReason::Invited);
    oidcSignIn($provider, ['sub' => 'subject-1', ...$claims])->assertRedirect();
    test()->assertAuthenticatedAs($user);
    keepSessionId();

    return $user;
}

it('lets an account without a password confirm its first second factor once with a fresh oidc sign-in', function () {
    passwordlessOidcAccount();

    $this->getJson('/confirmation/setup_totp')->assertOk()->assertJson(['confirmed' => false, 'kinds' => ['upstream_bootstrap']]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertOk()->assertJson(['kind' => 'upstream_bootstrap']);
    // The proof opens the set-up of the authenticator app.
    $this->postJson(route('two-factor.enable'))->assertOk();

    // Once: the sign-in is used up.
    // An empty list in assertJson would match any list; the exact value proves that no kind is offered.
    expect($this->getJson('/confirmation/setup_totp')->assertOk()->json('kinds'))->toBe([]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('refuses the upstream proof when the account already has a second factor', function () {
    passwordlessOidcAccount();
    // The signed-in instance: the test client keeps it between requests.
    $user = auth()->user();
    withConfirmedTotp($user);

    expect(app(ConfirmationProofs::class)->kindsFor($user->fresh(), SecurityAction::SetupTotp, session()->driver()))->toBe([ProofKind::Totp]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('refuses the upstream proof for any other action', function (SecurityAction $action) {
    passwordlessOidcAccount();

    $this->postJson('/confirmation/'.$action->value.'/upstream')->assertForbidden();
    // Still there for the set-up itself.
    $this->postJson('/confirmation/setup_totp/upstream')->assertOk();
})->with(fn () => array_map(fn (SecurityAction $a) => [$a], array_values(array_filter(SecurityAction::cases(), fn (SecurityAction $a) => ! $a->setsUpAFirstFactor()))));

it('refuses the upstream proof when the sign-in is not fresh', function () {
    // The provider authenticated the person 361 s ago at max_age 300 (60 s leeway).
    passwordlessOidcAccount(['auth_time' => time() - 361]);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('refuses the upstream proof once the sign-in is older than the proof lifetime', function () {
    passwordlessOidcAccount();

    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(301));
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
    CarbonImmutable::setTestNow();
});

it('refuses the upstream proof of another session', function () {
    $user = passwordlessOidcAccount();
    $marker = session('mfa.upstream_bootstrap');
    $context = session('mfa.context');

    // Another session of the same account, with both entries copied over.
    session()->invalidate();
    keepSessionId();
    $this->actingAs($user);
    session()->put('mfa.upstream_bootstrap', $marker);
    session()->put('mfa.context', $context);

    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

it('refuses the upstream proof of a password sign-in and of an account with a password', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['password' => null]);
    $this->actingAs($user);
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();

    auth()->logout();
    passwordlessOidcAccount();
    auth()->user()->forceFill(['password' => 'a-long-enough-password'])->save();
    $this->postJson('/confirmation/setup_totp/upstream')->assertForbidden();
});

// Task review I1: a session of an auto-linked identity that waits for the own
// factor proves the address at the provider, never the account. It sets up
// no first factor, with no kind of proof, whatever its marker says.
it('offers no proof for a first factor in a session of an auto-linked identity that waits for the own factor', function (?string $password, ProofKind $kind) {
    $provider = oidcProvider();
    $user = User::factory()->withRole(Roles::USER)->create(['password' => $password]);
    $session = session()->driver();
    $context = fn (?int $pending) => SessionAuthContext::upstream($user, LoginMethod::Oidc, MfaEvidence::NotProven, $provider->key(), $pending);
    $upstream = app(UpstreamBootstrap::class);
    $proofs = app(ConfirmationProofs::class);

    // Without a pending identity, the kind is there (the control).
    $context(null)->store($session);
    $upstream->remember($session, $user, $provider->key(), CarbonImmutable::now()->getTimestamp(), 300);
    expect($proofs->kindsFor($user, SecurityAction::SetupTotp, $session))->toBe([$kind]);

    $context(7)->store($session);
    expect($proofs->kindsFor($user, SecurityAction::SetupTotp, $session))->toBe([])
        ->and($upstream->usable($session, $user))->toBeFalse()
        ->and($upstream->consume($session, $user))->toBeFalse();
})->with([
    'without a password: the upstream sign-in' => [null, ProofKind::UpstreamBootstrap],
    'with a password: the password' => ['correct-horse-battery', ProofKind::PasswordBootstrap],
]);
