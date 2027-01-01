<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the OIDC tests (task 13). Loaded by tests/Pest.php. The
| provider is FakeIdp: synthetic keys and tokens, answered in process.
*/

use App\Identity\Oidc\GuardedOidcClient;
use App\Identity\Oidc\OidcHttpClient;
use App\Identity\Oidc\OidcProvider;
use App\Mfa\UpstreamMfaTrust;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Support\Oidc\FakeIdp;

const OIDC_CLIENT_ID = 'tesserarr-client';

/**
 * From here on the real client again, with every place for requests to sign-in providers taken for long
 * (App\Identity\ProviderSlots): the next request is not sent. A flow started at a fake ends this way.
 */
function allProviderPlacesTaken(): void
{
    app()->bind(OidcHttpClient::class, GuardedOidcClient::class);
    for ($place = 0; $place < 64; $place++) {
        Cache::add("sign-in-provider:all:{$place}", microtime(true) - 5, 30);
    }
}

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

/** Tiny images of 16 x 16 pixels for the provider logo (operator ruling 08.12.2026), made once with Pillow. */
const OIDC_LOGOS = [
    'png' => 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGUlEQVR4nGOUqzjBQApgIkn1qIZRDUNKAwBgxgF+DAqMFgAAAABJRU5ErkJggg==',
    'jpeg' => '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAQABADASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDFooor7E+RP//Z',
    'webp' => 'UklGRjoAAABXRUJQVlA4IC4AAAAQAgCdASoQABAAAUAmJaACdLoB+AH4AAPIAP7tTd/9QWCsy/ew/+jBcBwPeEAA',
];

/** The bytes of a logo fixture. */
function oidcLogoBytes(string $type = 'png'): string
{
    return (string) base64_decode(OIDC_LOGOS[$type], true);
}

/** An uploaded file with $bytes, under the name and type the browser claims. */
function oidcLogoUpload(string $bytes, string $name = 'logo.png', string $claimedType = 'image/png'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'logo');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, $claimedType, null, true);
}
