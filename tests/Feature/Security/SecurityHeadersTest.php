<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Security\SecurityHeaders;
use App\Models\User;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

// ADR-0023: every answer of the central instance carries the security headers,
// and the pages carry an enforced Content Security Policy. The policy is built
// in one place (App\Http\Security\SecurityHeaders); this file pins its exact
// text, so a new source cannot slip in without a line here that says so.

/** The nonce the policy of an answer names, or null when it names none. */
function nonceOf(string $policy): ?string
{
    return preg_match("/'nonce-([A-Za-z0-9+\\/]+)'/", $policy, $match) === 1 ? $match[1] : null;
}

/** The host (and port) the test client asks: the one of APP_URL. */
function hostOfTheTestClient(): string
{
    $url = (string) config('app.url');
    $port = parse_url($url, PHP_URL_PORT);

    return (string) parse_url($url, PHP_URL_HOST).($port === null ? '' : ':'.$port);
}

/** The sources a directive of a policy lists, in order. @return list<string> */
function sourcesOf(string $policy, string $directive): array
{
    foreach (explode('; ', $policy) as $part) {
        $words = explode(' ', $part);
        if (array_shift($words) === $directive) {
            return $words;
        }
    }

    return [];
}

// %1$s: the nonce, %2$s: the WebSocket address of the host the test client asks (the host of APP_URL).
const PAGE_POLICY = "default-src 'none'; script-src 'self'; style-src 'self' 'nonce-%1\$s'; img-src 'self' data:; font-src 'self'; connect-src 'self' %2\$s; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
const REFERENCE_POLICY = "default-src 'none'; script-src 'self' 'nonce-%s'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";
const DATA_POLICY = "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; sandbox";

it('enforces the page policy on a page, with a nonce for the one inline style and none for scripts', function () {
    $response = $this->get('/login')->assertOk();
    $policy = (string) $response->headers->get('Content-Security-Policy');
    $nonce = nonceOf($policy);

    expect($nonce)->not->toBeNull()
        ->and($policy)->toBe(sprintf(PAGE_POLICY, $nonce, 'ws://'.hostOfTheTestClient()))
        // Never on a page of the application, in no directive.
        ->and($policy)->not->toContain('unsafe-inline')
        ->and($policy)->not->toContain('unsafe-eval')
        ->and(sourcesOf($policy, 'script-src'))->toBe(["'self'"]);

    // The tags Vite and the font directive print carry exactly that nonce.
    $html = (string) $response->getContent();
    expect($html)->toContain('<style nonce="'.$nonce.'">')
        ->and(preg_match_all('/<script\b(?![^>]*type="application\/json")[^>]*>/', $html, $scripts))->toBeGreaterThan(0);
    foreach ($scripts[0] as $tag) {
        expect($tag)->toContain('nonce="'.$nonce.'"');
    }
    // No inline script at all on a page: only the JSON of Inertia, which is no script.
    expect(preg_match_all('/<script\b(?![^>]*\bsrc=)(?![^>]*type="application\/json")[^>]*>/', $html))->toBe(0);
});

it('uses a new nonce for every request', function () {
    $nonces = [];
    foreach (range(1, 3) as $_) {
        $nonces[] = nonceOf((string) $this->get('/login')->headers->get('Content-Security-Policy'));
    }

    expect($nonces)->each->not->toBeNull()
        ->and(array_unique($nonces))->toHaveCount(3);
});

it('gives the API reference its own policy and no other page the relaxed style rule', function () {
    $user = User::factory()->operator()->create();

    $response = $this->actingAs($user)->get('/docs/api')->assertOk();
    $policy = (string) $response->headers->get('Content-Security-Policy');
    $nonce = nonceOf($policy);

    expect($nonce)->not->toBeNull()
        ->and($policy)->toBe(sprintf(REFERENCE_POLICY, $nonce));
    // The start script of the reference is the one inline script, and it names the nonce of this answer.
    expect((string) $response->getContent())->toContain('<script nonce="'.$nonce.'">');

    // Its document is data: no page policy, no relaxed rule.
    $document = $this->actingAs($user)->get('/docs/api/openapi.json')->assertOk();
    expect($document->headers->get('Content-Security-Policy'))->toBe(DATA_POLICY);

    // A page of the application keeps the strict style rule next to it.
    $page = (string) $this->actingAs($user)->get('/dashboard')->headers->get('Content-Security-Policy');
    expect($page)->not->toContain('unsafe-inline');
});

it('puts the data policy on JSON, files and redirects of the API', function () {
    $user = User::factory()->operator()->create();
    Route::get('/_probe/file', fn () => response()->file(public_path('favicon.svg')));

    foreach ([
        $this->getJson('/api/v1/nothing-here'),
        $this->actingAs($user)->getJson('/api/v1/app/version'),
        $this->get('/_probe/file'),
    ] as $response) {
        expect($response->headers->get('Content-Security-Policy'))->toBe(DATA_POLICY)
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    }
});

it('sends the same set on every kind of answer: page, redirect, 404, error and 304', function () {
    Route::get('/_probe/boom', fn () => throw new RuntimeException('boom'));
    Route::get('/_probe/not-modified', fn (Request $request) => response('', 304));

    $nonces = [];
    foreach (['/login', '/', '/no/such/page', '/_probe/boom'] as $path) {
        $response = $this->get($path);
        foreach ([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
        ] as $name => $value) {
            expect($response->headers->get($name))->toBe($value, "$name on $path");
        }
        expect($response->headers->get('Permissions-Policy'))->toBe(SecurityHeaders::PERMISSIONS_POLICY, "Permissions-Policy on $path");
        $policy = (string) $response->headers->get('Content-Security-Policy');
        expect($policy)->not->toBe('', "policy on $path")
            ->and($policy)->not->toContain('unsafe-inline');
        $nonces[$path] = nonceOf($policy);
    }
    // No nonce twice, error pages included.
    expect(array_unique($nonces))->toHaveCount(count($nonces));

    // An error page paints with a stylesheet of this origin, no inline style at all (so it also paints in the
    // frame Inertia shows it in, where the nonce of the answer would not match).
    $error = $this->get('/no/such/page')->assertNotFound();
    expect((string) $error->getContent())->toContain('error-page.css')->not->toContain('<style');

    // 304 and 204 answers carry the set as well.
    $notModified = $this->get('/_probe/not-modified')->assertStatus(304);
    expect($notModified->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($notModified->headers->get('Content-Security-Policy'))->not->toBeNull();
});

it('keeps no copy of a page, also one without an account, that may go on to show those of one', function () {
    $response = $this->get('/login')->assertOk();

    expect($response->headers->getCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->getCacheControlDirective('public'))->toBeNull()
        ->and($response->headers->getCacheControlDirective('no-store'))->toBeTrue();

    // Even a route that asks for a public copy gets a private one: its page names a nonce.
    Route::get('/_probe/cached', fn () => response('<p>hi</p>')->header('Cache-Control', 'public, max-age=600'));
    $cached = $this->get('/_probe/cached')->assertOk();
    expect($cached->headers->getCacheControlDirective('public'))->toBeNull()
        ->and($cached->headers->getCacheControlDirective('private'))->toBeTrue();
});

it('names the live address of the page in connect-src, with the scheme of the page', function () {
    $plain = (string) $this->get('http://app.example.org/login')->headers->get('Content-Security-Policy');
    expect(sourcesOf($plain, 'connect-src'))->toBe(["'self'", 'ws://app.example.org']);

    // A port stays part of it: Reverb listens where the page does.
    $port = (string) $this->get('http://app.example.org:8443/login')->headers->get('Content-Security-Policy');
    expect(sourcesOf($port, 'connect-src'))->toBe(["'self'", 'ws://app.example.org:8443']);

    $secure = (string) $this->get('https://app.example.org/login')->headers->get('Content-Security-Policy');
    expect(sourcesOf($secure, 'connect-src'))->toBe(["'self'", 'wss://app.example.org']);
});

it('refuses a host that is not a host name in the policy', function () {
    // The Host header is validated by Symfony and by TrustHosts; the policy does not rely on either.
    expect(SecurityHeaders::liveSource(false, 'evil.example; script-src *'))->toBeNull()
        ->and(SecurityHeaders::liveSource(false, 'a b'))->toBeNull()
        ->and(SecurityHeaders::liveSource(true, '[2001:db8::1]:8443'))->toBe('wss://[2001:db8::1]:8443')
        ->and(SecurityHeaders::liveSource(false, 'app.example.org'))->toBe('ws://app.example.org');
});

it('sends no HSTS unless the operator asks for it', function () {
    // As shipped nothing is sent, not even on https: HSTS holds for every port and service of the host name.
    expect(config('tesserarr.hsts_max_age'))->toBeNull();
    $this->get('https://app.example.org/login')->assertHeaderMissing('Strict-Transport-Security');
});

it('sends HSTS only on a connection that is recognised as https, with the age the operator chose', function () {
    config(['tesserarr.hsts_max_age' => 600]);

    // Plain http: never (a browser ignores it there anyway, but the answer should not claim it).
    $this->get('http://app.example.org/login')->assertHeaderMissing('Strict-Transport-Security');

    // https: exactly the age, no subdomains, no preload.
    $this->get('https://app.example.org/login')->assertHeader('Strict-Transport-Security', 'max-age=600');
});

it('sends max-age=0 for 0, the withdrawal of what a browser remembers', function () {
    config(['tesserarr.hsts_max_age' => 0]);

    $this->get('https://app.example.org/login')->assertHeader('Strict-Transport-Security', 'max-age=0');
});

it('believes X-Forwarded-Proto only from a proxy it trusts', function () {
    $forwarded = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'app.example.org'];

    // No proxy trusted: a client cannot make the instance claim https.
    config(['tesserarr.hsts_max_age' => 31536000]);
    TrustProxies::at([]);
    $this->get('http://app.example.org/login', $forwarded)->assertHeaderMissing('Strict-Transport-Security');

    // The proxy is named (the test client connects from 127.0.0.1): its word counts.
    TrustProxies::at(['127.0.0.1']);
    $this->get('http://app.example.org/login', $forwarded)->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

it('keeps a policy a controller sets itself', function () {
    // The OIDC logo answers with a stricter policy of its own; the middleware only fills what is missing.
    Route::get('/_probe/own-policy', fn () => response('x')->header('Content-Security-Policy', "default-src 'none'; sandbox"));

    $this->get('/_probe/own-policy')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('forbids what the interface never uses and keeps what passkeys and copying need', function () {
    $policy = SecurityHeaders::PERMISSIONS_POLICY;

    foreach (['camera=()', 'microphone=()', 'geolocation=()', 'payment=()', 'usb=()'] as $off) {
        expect($policy)->toContain($off);
    }
    foreach (['publickey-credentials-get=(self)', 'publickey-credentials-create=(self)', 'clipboard-write=(self)'] as $kept) {
        expect($policy)->toContain($kept);
    }
});

it('has Caddy send the set on what Caddy answers itself, and only as a default for PHP', function () {
    // Static files and the answers of the web server never reach PHP: docker/Caddyfile covers them.
    $caddyfile = (string) file_get_contents(base_path('docker/Caddyfile'));

    expect($caddyfile)
        ->toContain('X-Content-Type-Options nosniff')
        ->toContain('?X-Frame-Options DENY')
        ->toContain('?Referrer-Policy same-origin')
        ->toContain('?Content-Security-Policy "'.SecurityHeaders::DATA_POLICY.'"')
        ->toContain('?Permissions-Policy "'.SecurityHeaders::PERMISSIONS_POLICY.'"');
});

it('keeps the headers of a page well under the 4 KiB buffer a default nginx in front reads them with', function () {
    $response = $this->get('/login')->assertOk();

    // A Link header with one entry per asset (and the nonce in each) made a page answer 502 behind nginx:
    // "upstream sent too big header" (ADR-0023). The page names its files in <link rel="modulepreload"> tags.
    expect($response->headers->has('Link'))->toBeFalse()
        ->and(strlen((string) $response->headers))->toBeLessThan(3072);
});

it('lets a local development server of Vite load its modules, and nobody else', function () {
    $hot = tempnam(sys_get_temp_dir(), 'hot');
    file_put_contents($hot, 'http://localhost:5173');
    Vite::useHotFile($hot);

    try {
        // Not local (the test environment): the hot file is not even read.
        $policy = (string) $this->get('/login')->headers->get('Content-Security-Policy');
        expect($policy)->not->toContain('5173');

        app()->detectEnvironment(fn () => 'local');
        $policy = (string) $this->get('/login')->headers->get('Content-Security-Policy');
        expect(sourcesOf($policy, 'script-src'))->toBe(["'self'", 'http://localhost:5173', 'ws://localhost:5173'])
            ->and($policy)->not->toContain('unsafe-inline')
            ->and(sourcesOf($policy, 'frame-ancestors'))->toBe(["'none'"]);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
        Vite::useHotFile(public_path('hot'));
        @unlink($hot);
    }
});

it('hands the nonce of the answer to Vite for the style elements it writes at run time', function () {
    $response = $this->get('/login')->assertOk();
    $nonce = nonceOf((string) $response->headers->get('Content-Security-Policy'));

    expect($nonce)->not->toBeNull()
        ->and($response->getContent())->toContain('<meta property="csp-nonce" nonce="'.$nonce.'">');
});

it('paints a status page the framework has no view for with the layout of the app, without an inline style', function () {
    Route::post('/_probe/post-only', fn () => 'ok');

    $response = $this->get('/_probe/post-only')->assertStatus(405);

    // Not Symfony's "An Error Occurred" page, whose style element carries no nonce (review of PR 281, M1).
    expect($response->getContent())->not->toContain('An Error Occurred')
        ->and($response->getContent())->not->toContain('<style')
        ->and($response->getContent())->toContain('error-page.css')
        ->and($response->getContent())->toContain(e(__('error_page.405.message')));
});

it('says in words, and in how long, that a page loaded in full was asked for too often', function () {
    Route::get('/_probe/throttled', fn () => 'ok')->middleware('throttle:1,1,probe');
    $this->get('/_probe/throttled')->assertOk();

    $response = $this->get('/_probe/throttled')->assertStatus(429);
    $seconds = (int) $response->headers->get('Retry-After');
    $sentence = $seconds < 60 ? __('request.throttled_seconds', ['seconds' => $seconds]) : __('request.throttled_minutes', ['minutes' => (int) ceil($seconds / 60)]);

    expect($response->getContent())->toContain(e($sentence))->toContain('error-page.css')->not->toContain('<style');
});

it('styles the status pages with a file, which an Inertia error frame under the policy of the page can load', function () {
    // Inertia shows the error answer of a visit in an iframe that inherits the policy of the page, where the nonce of
    // the answer never matches (review of PR 281, M3): a stylesheet of this origin is allowed by style-src 'self'.
    $css = (string) file_get_contents(public_path('error-page.css'));

    expect($css)->toContain('main {')
        ->and(view('errors.minimal')->render())->toContain('href="/error-page.css"');
});

it('replaces the nonce of Vite with a throwaway value when the request ends', function () {
    $middleware = app(AddSecurityHeaders::class);
    $request = Request::create('/login');
    $response = $middleware->handle($request, fn () => response('<p>hi</p>'));
    $used = Vite::cspNonce();

    expect($used)->toBe(SecurityHeaders::nonce($request));

    $middleware->terminate($request, $response);

    expect(Vite::cspNonce())->not->toBe($used)->not->toBeNull();
});
