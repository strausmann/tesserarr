<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\SignInReview;
use App\Audit\Actor;
use App\Authorization\Roles;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LinkIntent;
use App\Identity\LoginMethod;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mfa\ConfirmationProofs;
use App\Mfa\MfaEvidence;
use App\Mfa\RecoveryCodes;
use App\Mfa\SecurityAction;
use App\Mfa\SessionAuthContext;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\Settings;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\Mail\TestKeys;
use Tests\Support\Passkeys\VirtualAuthenticator;

/*
| The matrix of a review after a recovery (ADR-0037): for each thing an account has, what a session that may answer
| (signed in with what the recovery set up) and one that may not (signed in with something older) can do with it.
*/

/** An account that has one of everything, recovered through a new OIDC identity. */
function recoveredWithEverything(): User
{
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    $user->forceFill([
        'two_factor_secret' => encrypt('A2345A2345A2345A'), 'two_factor_confirmed_at' => now()->subDay(),
        'email' => 'kim@example.test', 'email_confirmed_at' => now()->subDay(), 'pgp_public_key' => 'a stored key',
    ])->save();
    $user->passkeys()->create(['name' => 'Old phone', 'credential_id' => 'bWF0cml4b2xk', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']]);
    $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => 'matrix-plex', 'email' => null]);
    app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp');
    test()->travel(1)->minutes();
    matrixRecover($user);

    return $user->fresh();
}

function matrixRecover(User $user): void
{
    $issued = app(InvitationService::class)->issue(Actor::console(), InvitationKind::Recovery, $user);
    app(InvitationService::class)->redeem($issued->plainToken, new IdentityClaim(LoginMethod::Oidc, 'example', 'matrix-new'), '192.0.2.2', factorAcknowledged: true);
}

/** Signs $user in for the next requests: `own` with the identity of the recovery, `other` with the older Plex link. */
function matrixSession(User $user, string $who, SecurityAction ...$confirmed): void
{
    $user = $user->fresh();
    $method = $who === 'own' ? LoginMethod::Oidc : LoginMethod::Plex;
    test()->actingAs($user, 'web');
    $identity = (int) $user->identities()->where('method', $method->value)->value('id');
    $store = app('session.store');
    SessionAuthContext::upstream($user, $method, MfaEvidence::Proven, $who === 'own' ? 'example' : 'plex', identityId: $identity)->withSecondFactor()->store($store);
    test()->withSession([
        SignInEpoch::SESSION_KEY => (int) $user->sign_in_epoch,
        SessionAuthContext::SESSION_KEY => $store->get(SessionAuthContext::SESSION_KEY),
        ...confirmedFor($user, ...$confirmed),
    ]);
}

/** @return list<string> */
function matrixKinds(User $user): array
{
    return array_column(app(SignInReview::class)->entries($user->fresh()), 'kind');
}

/** Whether a fresh confirmation for $action is to be had at all. */
function obtainable(User $user, SecurityAction $action): bool
{
    return app(ConfirmationProofs::class)->kindsFor($user->fresh(), $action, app('session.store')) !== [];
}

// Replace and remove, per thing: the confirmation it needs cannot be had by a session that may not answer.
it('lets only a session that may answer replace or remove', function (SecurityAction $action) {
    $user = recoveredWithEverything();
    // The holder's own second factor, so that there is something to confirm with.
    $own = $user->passkeys()->create(['name' => 'New phone', 'credential_id' => 'bWF0cml4b3du', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']]);
    app(SignInReview::class)->claim($user, 'passkey', (int) $own->id);

    matrixSession($user, 'other');
    expect(obtainable($user, $action))->toBeFalse();
    matrixSession($user, 'own');
    expect(obtainable($user, $action))->toBeTrue();
})->with([
    'password: replace, remove' => [SecurityAction::ChangePassword],
    'passkey: remove' => [SecurityAction::RemovePasskey],
    'app: replace' => [SecurityAction::SetupTotp],
    'app: remove' => [SecurityAction::RemoveTotp],
    'codes: replace' => [SecurityAction::RegenerateRecoveryCodes],
    'linked sign-in: add, remove' => [SecurityAction::LinkIdentity],
    'address: replace' => [SecurityAction::ChangeEmail],
    'PGP key: replace, remove' => [SecurityAction::PgpKey],
    'the answer itself' => [SecurityAction::SignInReview],
]);

it('takes nothing but the own factors as the confirmation', function () {
    $user = recoveredWithEverything();

    // A session that may answer, but the account has only factors from before: nothing confirms yet.
    matrixSession($user, 'own');
    expect(obtainable($user, SecurityAction::SignInReview))->toBeFalse()
        // Adding the holder's own factor stays possible with the old ones.
        ->and(obtainable($user, SecurityAction::AddPasskey))->toBeTrue();
});

// Create and replace through the routes: the holder's doing is its own, anybody else's is listed.
it('counts a new passkey as own only from a session that may answer', function (string $who, bool $listed) {
    $user = recoveredWithEverything();
    matrixSession($user, $who, SecurityAction::AddPasskey);

    $options = $this->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    $this->postJson(route('passkey.store'), ['name' => 'Added', 'credential' => (new VirtualAuthenticator)->register($options)])->assertSuccessful();

    expect(in_array('Added', array_column(app(SignInReview::class)->entries($user->fresh()), 'name'), true))->toBe($listed);
})->with(['own' => ['own', false], 'other' => ['other', true]]);

it('counts a new password as own only from a session that may answer', function (string $who, bool $listed) {
    $user = recoveredWithEverything();
    if ($who === 'other') {
        // Somebody else can only set a password where there is none: replacing one is refused above.
        $user->forceFill(['password' => null])->save();
    } else {
        $own = $user->passkeys()->create(['name' => 'New phone', 'credential_id' => 'bWF0cml4b3du', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']]);
        app(SignInReview::class)->claim($user, 'passkey', (int) $own->id);
    }
    matrixSession($user, $who, SecurityAction::ChangePassword);

    $this->put('/settings/password', ['current_password' => $who === 'own' ? 'password' : null, 'password' => 'a-long-new-password-1', 'password_confirmation' => 'a-long-new-password-1'])
        ->assertSessionHasNoErrors();

    expect($user->fresh()?->password)->not->toBeNull()
        ->and(in_array('password', matrixKinds($user), true))->toBe($listed);
})->with(['own' => ['own', false], 'other' => ['other', true]]);

it('counts new recovery codes as own only from a session that may answer', function (string $who, bool $listed) {
    $user = recoveredWithEverything();
    if ($who === 'other') {
        // None yet: making the first set is not replacing.
        app(RecoveryCodes::class)->forget($user);
    }
    matrixSession($user, $who, SecurityAction::RegenerateRecoveryCodes);
    if ($who === 'own') {
        test()->travel(1)->minutes();
    }

    $this->post('/account/recovery-codes')->assertSessionHasNoErrors()->assertRedirect(route('account.recovery-codes'));

    expect(in_array('codes', matrixKinds($user), true))->toBe($listed);
})->with(['own' => ['own', false], 'other' => ['other', true]]);

it('lists a new API token unless the session that may answer issued it, and lets only that one revoke', function (string $who, bool $listed, int $status) {
    $user = recoveredWithEverything();
    matrixSession($user, $who, SecurityAction::IssueToken);
    $id = $this->withHeader('X-Requested-With', 'tesserarr')
        ->postJson('/api/v1/app/tokens', ['name' => 'script', 'permissions' => ['catalog.browse'], 'expires' => '30'])
        ->assertCreated()->json('token.id');

    expect(in_array('token', matrixKinds($user), true))->toBe($listed);

    matrixSession($user, $who);
    $this->withHeader('X-Requested-With', 'tesserarr')->deleteJson("/api/v1/app/tokens/{$id}")->assertStatus($status);
})->with([
    // With entries to check, the other session revokes no token, not even the one it made.
    'own' => ['own', false, 204],
    'other' => ['other', true, 403],
]);

it('lists a second factor that somebody else sets up where the account has none, and still lets them', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => 'matrix-plex', 'email' => null]);
    matrixRecover($user);
    matrixSession($user, 'other', SecurityAction::SetupTotp);

    // The factor the account must have can be set up by any signed-in session (two-factor routes).
    $this->postJson('/user/two-factor-authentication')->assertOk();
    $secret = (string) $this->getJson('/user/two-factor-secret-key')->assertOk()->json('secretKey');
    $this->postJson('/user/confirmed-two-factor-authentication', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertOk();

    expect($user->fresh()?->two_factor_confirmed_at)->not->toBeNull()
        ->and(matrixKinds($user))->toContain('totp', 'codes');
});

it('lists an address, a key and a link by what they are now', function () {
    $user = recoveredWithEverything();
    $review = app(SignInReview::class);
    matrixSession($user, 'other');
    $review->adopt($user->fresh(), app('session.store'), 'email', 'intruder@example.test');
    $review->adopt($user->fresh(), app('session.store'), 'pgp', 'intruder key');
    $user->forceFill(['email' => 'intruder@example.test', 'pgp_public_key' => 'intruder key'])->save();
    $user->identities()->create(['method' => 'header', 'provider_key' => 'header', 'subject' => 'matrix-header', 'email' => null]);

    expect(matrixKinds($user))->toContain('email', 'pgp', 'identity');
});

it('keeps the own password own when the session signed in with it changes it', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim', 'password' => null]);
    $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => 'matrix-plex', 'email' => null]);
    matrixRecover($user);
    $user->fresh()?->forceFill(['password' => 'password', 'password_changed_at' => now()])->save();
    app(SignInReview::class)->claim($user->fresh(), 'password');
    $user = $user->fresh();
    test()->travel(1)->minutes();
    test()->actingAs($user, 'web');
    $store = app('session.store');
    SessionAuthContext::password($user, false)->withSecondFactor()->store($store);
    expect(app(SignInReview::class)->mayAnswer($user, $store))->toBeTrue();
    $this->withSession([
        SignInEpoch::SESSION_KEY => (int) $user->sign_in_epoch,
        SessionAuthContext::SESSION_KEY => $store->get(SessionAuthContext::SESSION_KEY),
        ...confirmedFor($user, SecurityAction::ChangePassword),
    ])->put('/settings/password', ['current_password' => 'password', 'password' => 'a-long-new-password-1', 'password_confirmation' => 'a-long-new-password-1'])
        ->assertSessionHasNoErrors();

    expect(matrixKinds($user))->not->toContain('password');
});

it('stays closed to everybody else while open, and ends once the list is empty and the holder looks', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    $user->identities()->create(['method' => 'plex', 'provider_key' => 'plex', 'subject' => 'matrix-plex', 'email' => null]);
    matrixRecover($user);
    $user->identities()->where('method', 'plex')->delete();
    $user->fresh()?->forceFill(['password' => null])->save();
    $review = app(SignInReview::class);
    $recalled = new SessionAuthContext($user->id, LoginMethod::Oidc, recalled: true);

    expect(matrixKinds($user))->toBe([]);
    $recalled->store(app('session.store'));
    expect($review->guards($user->fresh(), SecurityAction::LinkIdentity))->toBeTrue()
        ->and($review->allows($user->fresh(), app('session.store')))->toBeFalse();
    $review->closeIfDone($user->fresh(), app('session.store'));
    expect($user->fresh()?->sign_in_review)->not->toBeNull();

    matrixSession($user, 'own');
    $this->get('/account')->assertOk();
    expect($user->fresh()?->sign_in_review)->toBeNull();
});

it('counts a new address as own only from a session that may answer', function (string $who, bool $listed) {
    Mail::fake();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    $user = recoveredWithEverything();
    // The made-up key of the fixture could not encrypt the confirmation mail.
    $user->forceFill(['pgp_public_key' => null])->save();
    if ($who === 'own') {
        $own = $user->passkeys()->create(['name' => 'New phone', 'credential_id' => 'bWF0cml4b3du', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']]);
        app(SignInReview::class)->claim($user, 'passkey', (int) $own->id);
    } else {
        $user->forceFill(['email' => null, 'email_confirmed_at' => null])->save();
    }
    matrixSession($user, $who, SecurityAction::ChangeEmail);

    $this->from('/account')->put('/account/email', ['email' => 'next@example.test'])->assertSessionHasNoErrors();
    // Confirmed by the link: the account now holds it.
    $user->fresh()?->forceFill(['email' => 'next@example.test', 'email_confirmed_at' => now()])->save();

    expect(in_array('email', matrixKinds($user), true))->toBe($listed);
})->with(['own' => ['own', false], 'other' => ['other', true]]);

it('counts a new PGP key as own only from a session that may answer', function (string $who, bool $listed) {
    $user = recoveredWithEverything();
    if ($who === 'own') {
        $own = $user->passkeys()->create(['name' => 'New phone', 'credential_id' => 'bWF0cml4b3du', 'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000']]);
        app(SignInReview::class)->claim($user, 'passkey', (int) $own->id);
    } else {
        $user->forceFill(['pgp_public_key' => null, 'pgp_key_facts' => null])->save();
    }
    matrixSession($user, $who, SecurityAction::PgpKey);

    $this->from('/account')->put('/account/pgp-key', ['pgp_public_key' => TestKeys::pair()[0]])->assertSessionHasNoErrors();

    expect(in_array('pgp', matrixKinds($user), true))->toBe($listed);
})->with(['own' => ['own', false], 'other' => ['other', true]]);

it('counts a new authenticator app, and its codes, as own only from a session that may answer', function (string $who, bool $listed) {
    $user = recoveredWithEverything();
    $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
    app(RecoveryCodes::class)->forget($user);
    matrixSession($user, $who, SecurityAction::SetupTotp);
    test()->travel(1)->minutes();

    $this->postJson('/user/two-factor-authentication')->assertOk();
    $secret = (string) $this->getJson('/user/two-factor-secret-key')->assertOk()->json('secretKey');
    $this->postJson('/user/confirmed-two-factor-authentication', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertOk();

    expect(in_array('totp', matrixKinds($user), true))->toBe($listed)
        ->and(in_array('codes', matrixKinds($user), true))->toBe($listed);
})->with(['own' => ['own', false], 'other' => ['other', true]]);

it('takes a link made while the review is open as own, which only an entitled session gets to make', function () {
    app(Settings::class)->set('login.plex.enabled', true, Actor::cli('test'));
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'kim']);
    matrixRecover($user);
    $user->fresh()?->forceFill(['password' => 'password'])->save();
    $user->identities()->create(['method' => 'header', 'provider_key' => 'header', 'subject' => 'matrix-header', 'email' => null]);
    $intent = LinkIntent::unguarded(fn () => LinkIntent::query()->create([
        'user_id' => $user->id, 'session_id_hash' => hash('sha256', 'x'), 'target_method' => 'plex', 'target_provider_id' => null,
        'token_hash' => hash('sha256', 't'), 'expires_at' => now()->addMinutes(5),
    ]));

    $linked = app(IdentityLinker::class)->link($user->fresh(), $intent, new IdentityClaim(LoginMethod::Plex, 'plex', '4712'));

    expect(array_column(app(SignInReview::class)->entries($user->fresh()), 'id'))->not->toContain((int) $linked->id);
});
