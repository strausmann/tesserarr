<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Models\User;
use Tests\Support\Oidc\FakeIdp;

/*
| What an ID token has to carry (OpenID Connect Core 1.0, 3.1.3.7): every
| claim the sign-in relies on is refused when it is missing and when it is
| wrong. The verifier library checks some only when they are there, so each
| one is pinned here through the whole callback. Synthetic keys (FakeIdp).
*/

beforeEach(function () {
    $this->provider = oidcProvider();
    $this->user = User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($this->user, new IdentityClaim(LoginMethod::Oidc, $this->provider->key(), 'subject-1'), AttachReason::Invited);

    // One sign-in whose token is complete except for what $claims and $header change.
    $this->signInWith = function (array $claims = [], array $header = []) {
        $started = oidcStart($this->provider);
        fakeIdp()->willIssue($this->provider->issuer, array_merge(['sub' => 'subject-1', 'nonce' => $started['nonce']], $claims), header: $header);

        return $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]));
    };
});

it('signs in with a complete token', function () {
    ($this->signInWith)()->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($this->user);
});

it('refuses a token whose claim is missing or wrong', function (array $claims, array $header = []) {
    ($this->signInWith)($claims, $header)->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

    $this->assertGuest();
})->with([
    'nonce missing' => [['nonce' => FakeIdp::ABSENT]],
    'nonce null' => [['nonce' => null]],
    'nonce empty' => [['nonce' => '']],
    'nonce of another flow' => [['nonce' => 'not-the-nonce-of-this-flow']],
    'nonce as a number' => [['nonce' => 1]],
    'nonce as a list' => [['nonce' => ['x']]],
    'iss missing' => [['iss' => FakeIdp::ABSENT]],
    'iss of another issuer' => [['iss' => 'https://other.example.org/']],
    'aud missing' => [['aud' => FakeIdp::ABSENT]],
    'aud of another client' => [['aud' => 'another-client']],
    'exp missing' => [['exp' => FakeIdp::ABSENT]],
    'exp in the past' => [['exp' => 946684800]],
    'iat missing' => [['iat' => FakeIdp::ABSENT]],
    'iat in the future' => [['iat' => 4102444800]],
    'sub missing' => [['sub' => FakeIdp::ABSENT]],
    'sub empty' => [['sub' => '']],
    'sub as a number' => [['sub' => 1]],
    'sub of nobody' => [['sub' => 'subject-2']],
    'azp missing with several audiences' => [['aud' => ['tesserarr-client', 'another-client']]],
    'azp of another client with several audiences' => [['aud' => ['tesserarr-client', 'another-client'], 'azp' => 'another-client']],
    'azp of another client with one audience' => [['azp' => 'another-client']],
    'kid of no key' => [[], ['kid' => 'no-such-key']],
]);

it('accepts the shapes the specification allows', function (array $claims, array $header = []) {
    ($this->signInWith)($claims, $header)->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($this->user);
})->with([
    // One key in the key set: a token may leave `kid` out (Core 1.0, 10.1).
    'no kid' => [[], ['kid' => FakeIdp::ABSENT]],
    'several audiences with this client as azp' => [['aud' => ['tesserarr-client', 'another-client'], 'azp' => 'tesserarr-client']],
]);

it('refuses a token whose algorithm is missing or not a signature of the key set', function (array $header) {
    $started = oidcStart($this->provider);
    $part = fn (array $value): string => rtrim(strtr(base64_encode((string) json_encode($value)), '+/', '-_'), '=');
    $token = $part($header).'.'.$part([
        'iss' => $this->provider->issuer, 'aud' => 'tesserarr-client', 'sub' => 'subject-1',
        'nonce' => $started['nonce'], 'iat' => time(), 'exp' => time() + 300,
    ]).'.'.$part(['no' => 'signature']);
    fakeIdp()->willAnswerWithToken($this->provider->issuer, $token);

    $this->get(route('oidc.callback', ['provider' => 'home', 'code' => 'c', 'state' => $started['state']]))
        ->assertRedirect(route('login'))->assertSessionHasErrors('oidc');

    $this->assertGuest();
})->with([
    'alg missing' => [['typ' => 'JWT', 'kid' => 'test-key-1']],
    'alg none' => [['typ' => 'JWT', 'alg' => 'none']],
    'alg HS256' => [['typ' => 'JWT', 'alg' => 'HS256', 'kid' => 'test-key-1']],
]);
