<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the OIDC tests (task 13). Loaded by tests/Pest.php. The
| provider is FakeIdp: synthetic keys and tokens, answered in process.
*/

use App\Identity\Oidc\OidcHttpClient;
use App\Identity\Oidc\OidcProvider;
use App\Mfa\UpstreamMfaTrust;
use Illuminate\Testing\TestResponse;
use Tests\Support\Oidc\FakeIdp;

const OIDC_CLIENT_ID = 'tesserarr-client';

/** The fake provider bound as the OIDC HTTP client of this test. */
function fakeIdp(): FakeIdp
{
    if (! app()->bound(FakeIdp::class)) {
        app()->instance(FakeIdp::class, new FakeIdp);
        app()->bind(OidcHttpClient::class, fn () => app(FakeIdp::class));
    }

    return app(FakeIdp::class);
}

/**
 * An enabled provider with the fake issuer $issuer (registered at FakeIdp).
 *
 * @param  array<string, mixed>  $attributes
 */
function oidcProvider(string $slug = 'home', array $attributes = [], string $alg = 'RS256', array $discovery = []): OidcProvider
{
    $issuer = (string) ($attributes['issuer'] ?? 'https://idp-'.$slug.'.example.org/application/o/tesserarr/');
    fakeIdp()->addIssuer($issuer, $alg, $discovery);

    return OidcProvider::query()->create(array_merge([
        'slug' => $slug,
        'display_name' => ucfirst($slug),
        'issuer' => $issuer,
        'client_id' => OIDC_CLIENT_ID,
        'client_secret' => 'synthetic-client-secret',
        'enabled' => true,
        'mfa_trust' => UpstreamMfaTrust::RequireOwnFactor,
        'max_age' => 300,
        'sort_order' => 0,
    ], $attributes));
}

/**
 * Starts a sign-in at $provider and returns state and nonce of the
 * authorization request (from the Location of the answer).
 *
 * @param  array<string, string>  $body
 * @return array{state: string, nonce: string, url: string, query: array<string, string>}
 */
function oidcStart(OidcProvider $provider, array $body = []): array
{
    $response = test()->post(route('oidc.start', ['provider' => $provider->slug]), $body);
    $response->assertRedirect();
    $url = (string) $response->headers->get('Location');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return ['state' => (string) $query['state'], 'nonce' => (string) $query['nonce'], 'url' => $url, 'query' => $query];
}

/**
 * A whole sign-in: start, the provider issues an ID token with $claims
 * (nonce filled in), the callback with a code.
 *
 * @param  array<string, mixed>  $claims
 */
function oidcSignIn(OidcProvider $provider, array $claims, array $body = []): TestResponse
{
    $started = oidcStart($provider, $body);
    fakeIdp()->willIssue($provider->issuer, array_merge(['nonce' => $started['nonce']], $claims));

    return test()->get(route('oidc.callback', ['provider' => $provider->slug, 'code' => 'synthetic-code', 'state' => $started['state']]));
}

/**
 * The form of the provider settings, valid unless overridden.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function oidcForm(array $overrides = []): array
{
    return array_merge([
        'slug' => 'home',
        'display_name' => 'Home sign-in',
        'issuer' => 'https://auth.example.org/application/o/tesserarr/',
        'client_id' => 'tesserarr',
        'client_secret' => 'synthetic-client-secret',
        'scopes' => 'openid email profile',
        'enabled' => true,
        'mfa_trust' => 'require_own',
        'max_age' => 300,
        'sort_order' => 0,
        'auto_link_by_verified_email' => false,
        'logo_url' => '',
    ], $overrides);
}

/**
 * Sends the session cookie of the current session with the following
 * requests. The test client sends no cookies by itself, so every request
 * would start the session under a new id; the upstream proof is bound to the id.
 */
function keepSessionId(): void
{
    test()->withCredentials()->withCookie((string) config('session.cookie'), session()->getId());
}
