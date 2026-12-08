<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Identity\Oidc\OidcProvider;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The logo of an OIDC provider (operator ruling 08.12.2026): uploaded, kept
| and served by Tesserarr itself, so the sign-in page asks no other site.
| PNG, JPEG and WebP only, recognised by their content (never by the name or
| the type the browser claims), at most 256 KiB and 1024 x 1024 pixels. No
| SVG: an SVG is a document that can carry script, and Tesserarr has no
| sanitiser it would trust with the sign-in page. Served under a name made
| from its SHA-256, with its own type, nosniff, a sandbox and a cache of a
| year (a new logo has a new address).
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->actingAs($this->operator);
    $this->provider = oidcProvider();
});

/**
 * Uploads $file as the logo of $provider the way a browser sends a form with
 * a file: multipart, with its Content-Length (the route allows multipart and
 * refuses a body without a length, LimitRequestBody).
 */
function uploadLogo(OidcProvider $provider, UploadedFile $file, ?int $length = null): TestResponse
{
    $response = test()->withHeaders(['Content-Type' => 'multipart/form-data; boundary=tesserarr', 'Content-Length' => (string) ($length ?? (int) $file->getSize() + 512)])
        ->post(route('settings.oidc.logo.store', $provider), ['logo' => $file]);
    // The test client would send these headers with every later request.
    test()->flushHeaders();

    return $response;
}

/** The address of the logo the settings page shows for the only provider. */
function storedLogoUrl(): ?string
{
    $url = null;
    test()->get(route('settings.sign-in.edit'))->assertOk()->assertInertia(function (Assert $page) use (&$url) {
        $url = $page->toArray()['props']['oidc'][0]['logo'];
    });

    return $url;
}

it('uploads the logo of a provider and serves it itself', function (string $type, string $name, string $contentType) {
    $bytes = oidcLogoBytes($type);

    // The type the browser claims counts for nothing.
    uploadLogo($this->provider, oidcLogoUpload($bytes, $name, 'application/octet-stream'))->assertRedirect()->assertSessionHasNoErrors();

    $url = storedLogoUrl();
    expect($url)->toBe('/auth/oidc/logos/'.hash('sha256', $bytes));

    // Served to anybody (the sign-in page), by Tesserarr, never from elsewhere.
    auth()->logout();
    $response = $this->get((string) $url)->assertOk();
    expect($response->getContent())->toBe($bytes)
        ->and($response->headers->get('Content-Type'))->toBe($contentType)
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline; filename=logo.')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=31536000')->toContain('immutable');

    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('oidc.0.logo', $url));
    expect(AuditEntry::query()->where('action', AuditAction::OidcProviderChanged->value)->sole()->context)->toBe(['changed' => ['logo']]);
})->with([
    'png' => ['png', 'logo.png', 'image/png'],
    'jpeg, named .jpg' => ['jpeg', 'brand.jpg', 'image/jpeg'],
    'webp, named without an extension' => ['webp', 'logo', 'image/webp'],
]);

it('refuses a logo larger than 256 KiB', function () {
    // A real PNG with trailing bytes: valid as an image, too large as a logo.
    $bytes = oidcLogoBytes().str_repeat("\0", 256 * 1024);

    uploadLogo($this->provider, oidcLogoUpload($bytes))->assertSessionHasErrors(['logo' => __('oidc.logo.too_large')]);

    expect(storedLogoUrl())->toBeNull();
});

it('refuses a body far over the limit before it reads it', function () {
    $bytes = oidcLogoBytes().str_repeat("\0", 1024 * 1024);

    uploadLogo($this->provider, oidcLogoUpload($bytes))->assertStatus(413);
    // A body that declares less than it carries: the parsed file counts.
    uploadLogo($this->provider, oidcLogoUpload($bytes), length: 600)->assertStatus(413);

    expect(storedLogoUrl())->toBeNull();
});

it('refuses a file that only claims to be an image', function (string $bytes, string $name, string $claimedType) {
    uploadLogo($this->provider, oidcLogoUpload($bytes, $name, $claimedType))->assertSessionHasErrors(['logo' => __('oidc.logo.type')]);

    expect(storedLogoUrl())->toBeNull();
})->with([
    'html named logo.png' => ['<html><script>alert(1)</script></html>', 'logo.png', 'image/png'],
    'svg named logo.png' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'logo.png', 'image/png'],
    'svg as svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', 'logo.svg', 'image/svg+xml'],
    'a gif' => [base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 'logo.gif', 'image/gif'],
    'the png signature and a script' => ["\x89PNG\r\n\x1a\n<script>alert(1)</script>", 'logo.png', 'image/png'],
]);

it('replaces and removes the logo of a provider', function () {
    uploadLogo($this->provider, oidcLogoUpload(oidcLogoBytes('png')))->assertSessionHasNoErrors();
    $first = (string) storedLogoUrl();

    uploadLogo($this->provider, oidcLogoUpload(oidcLogoBytes('webp'), 'logo.webp', 'image/webp'))->assertSessionHasNoErrors();
    $second = (string) storedLogoUrl();
    expect($second)->toBe('/auth/oidc/logos/'.hash('sha256', oidcLogoBytes('webp')));
    $this->get($first)->assertNotFound();
    $this->get($second)->assertOk()->assertHeader('Content-Type', 'image/webp');

    // Saving the provider's settings keeps the logo.
    $this->put(route('settings.oidc.update', $this->provider), oidcForm(['client_secret' => '', 'display_name' => 'Renamed', 'issuer' => $this->provider->issuer, 'client_id' => OIDC_CLIENT_ID]))
        ->assertSessionHasNoErrors();
    expect(storedLogoUrl())->toBe($second);

    $this->delete(route('settings.oidc.logo.destroy', $this->provider))->assertRedirect();
    expect(storedLogoUrl())->toBeNull();
    $this->get($second)->assertNotFound();
    $logoChanges = AuditEntry::query()->where('action', AuditAction::OidcProviderChanged->value)->pluck('context')
        ->filter(fn ($context) => $context === ['changed' => ['logo']]);
    expect($logoChanges)->toHaveCount(3);
});

it('removes the logo with its provider', function () {
    uploadLogo($this->provider, oidcLogoUpload(oidcLogoBytes()))->assertSessionHasNoErrors();
    $url = (string) storedLogoUrl();

    $this->withSession(confirmedFor($this->operator, SecurityAction::OidcProvider))->delete(route('settings.oidc.destroy', $this->provider))->assertSessionHasNoErrors();

    $this->get($url)->assertNotFound();
});

it('lets only accounts with login_methods.manage set a logo', function () {
    $friend = User::factory()->create();

    $this->actingAs($friend);
    uploadLogo($this->provider, oidcLogoUpload(oidcLogoBytes()))->assertForbidden();
    $this->delete(route('settings.oidc.logo.destroy', $this->provider))->assertForbidden();
});

it('serves a logo without a session or a cookie, so a shared cache never keeps one (rereview N1)', function () {
    uploadLogo($this->provider, oidcLogoUpload(oidcLogoBytes()))->assertSessionHasNoErrors();
    $url = (string) storedLogoUrl();
    auth()->logout();

    $response = $this->get($url)->assertOk();

    // Cached publicly for a year: nothing in it may belong to one visitor.
    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->has('Set-Cookie'))->toBeFalse()
        ->and($response->headers->get('Cache-Control'))->toContain('public');
});

it('answers 404 for a logo nobody stored and for an address that is no hash', function () {
    $this->get('/auth/oidc/logos/'.str_repeat('a', 64))->assertNotFound();
    $this->get('/auth/oidc/logos/logo.png')->assertNotFound();
});
