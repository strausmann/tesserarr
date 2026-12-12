<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\ConfirmationProofs;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use App\Models\User;
use Tests\Support\Passkeys\VirtualAuthenticator;

/*
| Passkeys (task 11): signing in with a user-verified passkey, and adding one
| to an account that has a second factor only with a fresh confirmation.
*/

/** Registers a passkey for the signed-in $user through Fortify's routes, with a proof issued directly. */
function addPasskeyFor(User $user, ?VirtualAuthenticator $authenticator = null): VirtualAuthenticator
{
    $authenticator ??= new VirtualAuthenticator;
    app(ConfirmationProofs::class)->issue(session()->driver(), $user, SecurityAction::AddPasskey, ProofKind::Passkey);

    $options = test()->actingAs($user)->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    test()->postJson(route('passkey.store'), ['name' => 'Laptop', 'credential' => $authenticator->register($options)])->assertSuccessful();

    return $authenticator;
}

it('signs in with a user-verified passkey', function () {
    $user = User::factory()->create();
    $authenticator = addPasskeyFor($user);
    auth()->logout();
    $this->flushSession();

    $options = $this->getJson(route('passkey.login-options'))->assertOk()->json('options');
    expect($options['userVerification'])->toBe('required');

    $this->postJson(route('passkey.login'), ['credential' => $authenticator->assert($options)])->assertSuccessful();

    $this->assertAuthenticatedAs($user);
});

it('refuses a passkey that was not user-verified', function () {
    $user = User::factory()->create();
    $verified = addPasskeyFor($user);
    auth()->logout();
    $this->flushSession();

    // The same credential, now answered without user verification (UV flag off).
    $options = $this->getJson(route('passkey.login-options'))->json('options');
    $this->postJson(route('passkey.login'), ['credential' => $verified->withoutUserVerification()->assert($options)])->assertStatus(422);

    $this->assertGuest();
});

it('does not sign in a locked account with its passkey', function () {
    $user = User::factory()->create();
    $authenticator = addPasskeyFor($user);
    auth()->logout();
    $this->flushSession();
    $user->forceFill(['locked_at' => now()])->save();

    $options = $this->getJson(route('passkey.login-options'))->json('options');
    $this->postJson(route('passkey.login'), ['credential' => $authenticator->assert($options)])->assertStatus(422);

    $this->assertGuest();
});

it('requires confirmation for a second passkey', function () {
    $user = User::factory()->create();
    addPasskeyFor($user);

    // Without a fresh proof, neither the options nor the credential are accepted.
    $this->actingAs($user)->getJson(route('passkey.registration-options'))
        ->assertForbidden()->assertJson(['error' => 'confirmation_required', 'action' => 'add_passkey']);
    $this->postJson(route('passkey.store'), ['name' => 'Phone', 'credential' => (new VirtualAuthenticator)->register([
        'rp' => ['id' => 'localhost'], 'user' => ['id' => 'AA'], 'challenge' => 'AA',
    ])])->assertForbidden();

    expect($user->passkeys()->count())->toBe(1);
});

it('throttles password and passkey login per username and address', function () {
    // Go audit #5.1: a bounded number of attempts per name and address
    // (password) and per credential and address (passkey), in the cache.
    $user = User::factory()->create(['username' => 'sam']);

    foreach (range(1, 5) as $i) {
        $this->post(route('login.store'), ['login' => 'sam', 'password' => 'wrong'])->assertStatus(302);
    }
    $this->post(route('login.store'), ['login' => 'sam', 'password' => 'wrong'])->assertTooManyRequests();

    $credential = ['id' => 'AAAA', 'rawId' => 'AAAA', 'type' => 'public-key', 'response' => ['clientDataJSON' => 'e30']];
    foreach (range(1, 10) as $i) {
        $this->postJson(route('passkey.login'), ['credential' => $credential])->assertStatus(422);
    }
    $this->postJson(route('passkey.login'), ['credential' => $credential])->assertTooManyRequests();
    $this->assertGuest();
});

it('accepts a passkey from an origin named in TESSERARR_PASSKEY_ORIGINS and none other', function () {
    $user = User::factory()->create();
    config(['passkeys.allowed_origins' => [rtrim((string) config('app.url'), '/'), 'http://localhost:8443']]);

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::AddPasskey));
    $options = $this->getJson(route('passkey.registration-options'))->json('options');
    $this->postJson(route('passkey.store'), ['name' => 'Other port', 'credential' => (new VirtualAuthenticator('http://localhost:8443'))->register($options)])->assertSuccessful();

    $this->withSession(confirmedFor($user, SecurityAction::AddPasskey));
    $options = $this->getJson(route('passkey.registration-options'))->json('options');
    $this->postJson(route('passkey.store'), ['name' => 'Foreign', 'credential' => (new VirtualAuthenticator('http://evil.example.org'))->register($options)])->assertUnprocessable();

    expect($user->passkeys()->count())->toBe(1);
});
