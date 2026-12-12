<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Identity\AttachReason;
use App\Identity\IdentityClaim;
use App\Identity\IdentityLinker;
use App\Identity\LoginMethod;
use App\Mfa\MfaEvidence;
use App\Mfa\SessionAuthContext;
use App\Models\User;

/*
| The shapes of ID tokens of the providers Spec 9.3 names (task 13), each as
| its own provider configuration with its own synthetic key set (FakeIdp):
| issuer form, signing algorithm, client authentication and the claims a
| sign-in with a second factor carries. Nothing here comes from a real
| provider; the shapes follow the providers' public documentation:
|
| - authentik: issuer with a trailing slash per application, amr since 2024.
| - Authelia: issuer without a path, ES256 possible, amr pwd/otp/mfa.
| - Keycloak: issuer /realms/<realm>; amr only with the mapper
|   "Authentication Method Reference (AMR)".
| - Entra ID: tenant-specific v2.0 issuer; amr and auth_time are optional
|   claims that the app registration must add (optional claims reference,
|   https://learn.microsoft.com/entra/identity-platform/optional-claims-reference),
|   no email_verified, so auto-link never applies.
| - Zitadel, with a reservation: only the RFC 8176 values of its amr count.
*/

dataset('providers', [
    'authentik' => ['https://auth.example.org/application/o/tesserarr/', 'RS256', [], [
        'sub' => '7c5d2e0b1f9a4c3e8d6b5a4f3e2d1c0b9a8f7e6d5c4b3a2f1e0d9c8b7a6f5e4d',
        'email' => 'kim@example.org', 'email_verified' => true, 'preferred_username' => 'kim', 'name' => 'Kim',
        'amr' => ['pwd', 'mfa'], 'acr' => 'goauthentik.io/providers/oauth2/default',
    ], MfaEvidence::Proven],
    'authelia' => ['https://auth.example.org', 'ES256', [], [
        'sub' => 'b0e5b2c1-6a3f-4d8e-9c7b-2a1f0e9d8c7b', 'email' => 'kim@example.org', 'email_verified' => true,
        'preferred_username' => 'kim', 'amr' => ['pwd', 'otp', 'mfa'],
    ], MfaEvidence::Proven],
    'keycloak' => ['https://sso.example.org/realms/home', 'RS256', [], [
        'sub' => 'f3a1c2d4-5b6e-4f70-8192-a3b4c5d6e7f8', 'email' => 'kim@example.org', 'email_verified' => true,
        'preferred_username' => 'kim', 'amr' => ['pwd', 'otp'], 'acr' => '1', 'typ' => 'ID', 'azp' => OIDC_CLIENT_ID,
    ], MfaEvidence::Proven],
    'keycloak without the amr mapper' => ['https://sso.example.org/realms/home', 'RS256', [], [
        'sub' => 'f3a1c2d4-5b6e-4f70-8192-a3b4c5d6e7f8', 'email' => 'kim@example.org', 'email_verified' => true, 'acr' => '1',
    ], MfaEvidence::NotProven],
    'entra id' => ['https://login.microsoftonline.com/00000000-0000-0000-0000-000000000000/v2.0', 'RS256',
        ['token_endpoint_auth_methods_supported' => ['client_secret_post', 'private_key_jwt', 'client_secret_basic']], [
            'sub' => 'AAAAAAAAAAAAAAAAAAAAAIkzqFVrSaSaFHy782bbtaQ', 'oid' => '00000000-0000-0000-66f3-3332eca7ea81',
            'tid' => '00000000-0000-0000-0000-000000000000', 'preferred_username' => 'kim@example.org', 'name' => 'Kim',
            'amr' => ['pwd', 'mfa'], 'ver' => '2.0',
        ], MfaEvidence::Proven],
    'zitadel (reservation)' => ['https://zitadel.example.org', 'RS256', [], [
        'sub' => '232685602728165377', 'email' => 'kim@example.org', 'email_verified' => true,
        'amr' => ['user', 'pwd', 'otp'],
    ], MfaEvidence::Proven],
]);

it('signs in with the id token of each provider and reads its second factor', function (string $issuer, string $alg, array $discovery, array $claims, MfaEvidence $evidence) {
    $provider = oidcProvider('contract', ['issuer' => $issuer], $alg, $discovery);
    $user = User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), (string) $claims['sub']), AttachReason::Invited);

    oidcSignIn($provider, $claims)->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
    expect(SessionAuthContext::of(session()->driver(), $user)?->upstreamEvidence)->toBe($evidence);
})->with('providers');

it('authenticates at the token endpoint the way each provider announces', function (string $issuer, string $alg, array $discovery, array $claims) {
    $provider = oidcProvider('contract', ['issuer' => $issuer], $alg, $discovery);
    $user = User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), (string) $claims['sub']), AttachReason::Invited);

    oidcSignIn($provider, $claims)->assertRedirect(route('home'));

    $token = fakeIdp()->lastRequestTo('/token');
    // client_secret_basic wherever it is announced (all six); the secret never in the body then.
    expect($token?->getHeaderLine('Authorization'))->toStartWith('Basic ')
        ->and((string) $token?->getBody())->not->toContain('synthetic-client-secret');
})->with('providers');

it('posts the client secret to a provider that announces only client_secret_post', function () {
    $provider = oidcProvider('post-only', [], 'RS256', ['token_endpoint_auth_methods_supported' => ['client_secret_post']]);
    $user = User::factory()->withRole(Roles::USER)->create();
    app(IdentityLinker::class)->attach($user, new IdentityClaim(LoginMethod::Oidc, $provider->key(), 's'), AttachReason::Invited);

    oidcSignIn($provider, ['sub' => 's'])->assertRedirect(route('home'));

    parse_str((string) fakeIdp()->lastRequestTo('/token')?->getBody(), $form);
    expect($form['client_secret'] ?? null)->toBe('synthetic-client-secret')
        ->and(fakeIdp()->lastRequestTo('/token')?->hasHeader('Authorization'))->toBeFalse();
});
