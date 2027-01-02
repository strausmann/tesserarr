<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Strausmann\JmapClient\Auth\AuthorizationCodeFlow;
use Strausmann\JmapClient\Auth\AuthorizationServer;
use Strausmann\JmapClient\Auth\ClientRegistrar;
use Strausmann\JmapClient\Auth\DeviceFlow;
use Strausmann\JmapClient\Auth\MetadataClient;
use Strausmann\JmapClient\Auth\TokenEndpoint;
use Strausmann\JmapClient\Auth\TokenRefresher;
use Strausmann\JmapClient\Auth\TokenSet;
use Strausmann\JmapClient\Discovery\DiscoveredSession;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Discovery\SessionLocator;
use Strausmann\JmapClient\Exceptions\AuthorizationDenied;
use Strausmann\JmapClient\Exceptions\DeviceCodeExpired;
use Strausmann\JmapClient\Exceptions\MissingMailScope;
use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Strausmann\JmapClient\Exceptions\ReauthRequired;
use Strausmann\JmapClient\Tests\FakeDns;
use Strausmann\JmapClient\Tests\MemoryTokenStore;
use Strausmann\JmapClient\Tests\Support;

/*
| OAuth for the sending account: metadata (RFC 9728, RFC 8414), dynamic
| registration (RFC 7591), the device flow (RFC 8628), the authorization code
| flow with PKCE (RFC 7636) and the rotating refresh (Stalwart: a replaced
| refresh token revokes the grant). Answers after the RFC examples and what
| Stalwart sends.
*/

function oauthGuard(): HostGuard
{
    return new HostGuard(new FakeDns(['mail.example.org' => ['93.184.216.20']]));
}

function oauthServer(): AuthorizationServer
{
    return AuthorizationServer::fromArray(Support::json('authorization-server.json'));
}

function tokenAnswer(string $access, string $refresh, int $expiresIn = 3600, string $scope = 'urn:ietf:params:oauth:scope:mail'): array
{
    return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => $expiresIn, 'refresh_token' => $refresh, 'scope' => $scope];
}

afterEach(fn () => CarbonImmutable::setTestNow());

it('finds the authorization server when the session answers 200 without accounts', function () {
    $http = Support::http([
        'https://mail.example.org/jmap/session' => Factory::response(Support::fixture('session-anonymous.json')),
        'https://mail.example.org/jmap/' => Factory::response('', 401, ['WWW-Authenticate' => 'Bearer realm="Stalwart Server", resource_metadata="https://mail.example.org/.well-known/oauth-protected-resource/jmap/"']),
        'https://mail.example.org/.well-known/oauth-protected-resource/jmap/' => Factory::response(Support::fixture('protected-resource.json')),
        'https://mail.example.org/.well-known/oauth-authorization-server' => Factory::response(Support::fixture('authorization-server.json')),
    ]);
    $guard = oauthGuard();
    $found = (new SessionLocator($http, new FakeDns(['mail.example.org' => ['93.184.216.20']]), $guard))->fromUrl('https://mail.example.org/jmap/session');
    $metadata = new MetadataClient($http, $guard);

    expect($found->signInRequired)->toBeTrue()->and($found->challenge)->toBeNull();
    $issuer = $metadata->issuerFor($found);
    $server = $metadata->authorizationServer($issuer);

    expect($issuer)->toBe('https://mail.example.org')
        ->and($server->deviceAuthorizationEndpoint)->toBe('https://mail.example.org/auth/device')
        ->and($server->supportsDeviceFlow())->toBeTrue();
    $http->assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://mail.example.org/jmap/' && ! $r->hasHeader('Authorization'));
});

it('falls back to the well-known protected resource metadata and to openid discovery', function () {
    $http = Support::http([
        'https://mail.example.org/.well-known/oauth-protected-resource/jmap/session' => Factory::response('', 404),
        'https://mail.example.org/.well-known/oauth-protected-resource' => Factory::response(Support::fixture('protected-resource.json')),
        'https://mail.example.org/.well-known/oauth-authorization-server' => Factory::response('', 404),
        'https://mail.example.org/.well-known/openid-configuration' => Factory::response(Support::fixture('authorization-server.json')),
    ]);
    $metadata = new MetadataClient($http, oauthGuard());
    $found = new DiscoveredSession('https://mail.example.org/jmap/session', 'manual', true);

    expect($metadata->authorizationServer($metadata->issuerFor($found))->tokenEndpoint)->toBe('https://mail.example.org/auth/token');
});

it('refuses metadata whose issuer is not the one asked for', function () {
    $json = Support::json('authorization-server.json');
    $json['issuer'] = 'https://attacker.example.net';
    $http = Support::http(['https://mail.example.org/.well-known/oauth-authorization-server' => Factory::response(json_encode($json))]);

    expect(fn () => (new MetadataClient($http, oauthGuard()))->authorizationServer('https://mail.example.org'))
        ->toThrow(OAuthFailed::class, 'issuer_mismatch');
});

it('registers a client dynamically and runs the device flow', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $http = Support::http([
        'https://mail.example.org/auth/register' => Factory::response(['client_id' => 'swc1.EXAMPLE_client'], 201),
        'https://mail.example.org/auth/device' => Factory::response(Support::fixture('device-authorization.json')),
        'https://mail.example.org/auth/token' => new ResponseSequence([
            Factory::response(['error' => 'authorization_pending'], 400),
            Factory::response(Support::fixture('token.json')),
        ]),
    ]);
    $endpoint = new TokenEndpoint($http, oauthGuard());

    $clientId = (new ClientRegistrar($endpoint))->register(oauthServer(), 'Tesserarr');
    $flow = new DeviceFlow($endpoint);
    $device = $flow->start(oauthServer(), $clientId);
    $slept = [];
    $tokens = $flow->await(oauthServer(), $clientId, $device, function (int $seconds) use (&$slept) {
        $slept[] = $seconds;
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($seconds));
    });

    expect($clientId)->toBe('swc1.EXAMPLE_client')
        ->and($device->userCode)->toBe('WDJB-MJHT')
        ->and($device->verificationUriComplete)->toBe('https://mail.example.org/device?user_code=WDJB-MJHT')
        ->and($tokens->accessToken)->toBe('EXAMPLE_access_token_one')
        ->and($tokens->refreshToken)->toBe('EXAMPLE_refresh_token_one')
        ->and($slept)->toBe([5, 5]);
    $http->assertSent(fn (Request $r) => $r->url() === 'https://mail.example.org/auth/register'
        && $r['token_endpoint_auth_method'] === 'none'
        && $r['grant_types'] === ['urn:ietf:params:oauth:grant-type:device_code', 'refresh_token']
        && $r['scope'] === MissingMailScope::SCOPE);
    $http->assertSent(fn (Request $r) => $r->url() === 'https://mail.example.org/auth/token'
        && $r['grant_type'] === DeviceFlow::GRANT && $r['device_code'] === 'GmRhmhcxhwAzkoEqiMEg_DnyEysNkuNhszIySk9eS'
        && $r['client_id'] === 'swc1.EXAMPLE_client');
});

it('polls no faster than the server interval and stops on expiry', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $http = Support::http([
        'https://mail.example.org/auth/device' => Factory::response(['device_code' => 'EXAMPLE_device', 'user_code' => 'ABCD-EFGH', 'verification_uri' => 'https://mail.example.org/device', 'expires_in' => 30, 'interval' => 5]),
        'https://mail.example.org/auth/token' => new ResponseSequence([
            Factory::response(['error' => 'slow_down'], 400),
            Factory::response(['error' => 'authorization_pending'], 400),
            Factory::response(['error' => 'authorization_pending'], 400),
        ]),
    ]);
    $flow = new DeviceFlow(new TokenEndpoint($http, oauthGuard()));
    $device = $flow->start(oauthServer(), 'swc1.EXAMPLE_client');

    // Too early: answered without asking the server.
    expect($flow->poll(oauthServer(), 'swc1.EXAMPLE_client', $device)->isComplete())->toBeFalse();
    expect(count($http->recorded()))->toBe(1);

    $slept = [];
    $expired = false;
    try {
        $flow->await(oauthServer(), 'swc1.EXAMPLE_client', $device, function (int $s) use (&$slept) {
            $slept[] = $s;
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($s));
        });
    } catch (DeviceCodeExpired) {
        $expired = true;
    }
    expect($expired)->toBeTrue();

    // 5, then slow_down adds five seconds (RFC 8628 §3.5), then the code expires at 30 s.
    expect($slept)->toBe([5, 10, 10, 5])
        ->and(count($http->recorded()))->toBe(4);
});

it('stops when the person declines or the server reports expiry', function (array $answer, string $exception) {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $http = Support::http([
        'https://mail.example.org/auth/device' => Factory::response(Support::fixture('device-authorization.json')),
        'https://mail.example.org/auth/token' => Factory::response($answer, 400),
    ]);
    $flow = new DeviceFlow(new TokenEndpoint($http, oauthGuard()));
    $device = $flow->start(oauthServer(), 'swc1.EXAMPLE_client');
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5));

    expect(fn () => $flow->poll(oauthServer(), 'swc1.EXAMPLE_client', $device))->toThrow($exception);
})->with([
    'access_denied' => [['error' => 'access_denied'], AuthorizationDenied::class],
    'expired_token' => [['error' => 'expired_token'], DeviceCodeExpired::class],
    'other' => [['error' => 'invalid_client', 'error_description' => 'client EXAMPLE_secret unknown'], OAuthFailed::class],
]);

it('stores the rotated refresh token and never reuses the old one', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $store = new MemoryTokenStore;
    $store->tokens['mail'] = new TokenSet('EXAMPLE_access_0', 'EXAMPLE_refresh_0', CarbonImmutable::now()->addSeconds(30));
    $http = Support::http(['https://mail.example.org/auth/token' => new ResponseSequence([
        Factory::response(tokenAnswer('EXAMPLE_access_1', 'EXAMPLE_refresh_1', 60)),
        Factory::response(tokenAnswer('EXAMPLE_access_2', 'EXAMPLE_refresh_2')),
    ])]);
    $refresher = new TokenRefresher(new TokenEndpoint($http, oauthGuard()), $store);

    expect($refresher->accessToken('mail', 'https://mail.example.org/auth/token', 'swc1.EXAMPLE_client'))->toBe('EXAMPLE_access_1');
    expect($refresher->accessToken('mail', 'https://mail.example.org/auth/token', 'swc1.EXAMPLE_client'))->toBe('EXAMPLE_access_2');

    $sent = collect($http->recorded())->map(fn (array $pair) => $pair[0]['refresh_token'])->all();
    expect($sent)->toBe(['EXAMPLE_refresh_0', 'EXAMPLE_refresh_1'])
        ->and($store->saved)->toBe(['EXAMPLE_refresh_1', 'EXAMPLE_refresh_2'])
        ->and($store->current('mail')?->refreshToken)->toBe('EXAMPLE_refresh_2');
});

it('keeps the refresh token when the answer brings no new one', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $store = new MemoryTokenStore;
    $store->tokens['mail'] = new TokenSet('EXAMPLE_access_0', 'EXAMPLE_refresh_0', CarbonImmutable::now());
    $http = Support::http(['https://mail.example.org/auth/token' => Factory::response(['access_token' => 'EXAMPLE_access_1', 'expires_in' => 3600])]);

    (new TokenRefresher(new TokenEndpoint($http, oauthGuard()), $store))->accessToken('mail', 'https://mail.example.org/auth/token', 'c');

    expect($store->current('mail')?->refreshToken)->toBe('EXAMPLE_refresh_0');
});

it('serialises concurrent refreshes per account', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $store = new MemoryTokenStore;
    $store->tokens['mail'] = new TokenSet('EXAMPLE_access_0', 'EXAMPLE_refresh_0', CarbonImmutable::now()->addSeconds(10));
    $http = Support::http(['https://mail.example.org/auth/token' => Factory::response(tokenAnswer('EXAMPLE_access_2', 'EXAMPLE_refresh_2'))]);
    // While this process waits for the lock, another one refreshes and saves
    // the rotated tokens (and with them retires EXAMPLE_refresh_0).
    $store->whileWaiting = function () use ($store) {
        $store->save('mail', new TokenSet('EXAMPLE_access_1', 'EXAMPLE_refresh_1', CarbonImmutable::now()->addHour()));
    };

    $token = (new TokenRefresher(new TokenEndpoint($http, oauthGuard()), $store))->accessToken('mail', 'https://mail.example.org/auth/token', 'c');

    // It reads the tokens inside the lock, finds the fresh ones and never sends the retired refresh token.
    expect($token)->toBe('EXAMPLE_access_1')
        ->and(count($http->recorded()))->toBe(0)
        ->and($store->maxDepth)->toBe(1);
});

it('flags reauth_required on invalid_grant', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $store = new MemoryTokenStore;
    $store->tokens['mail'] = new TokenSet('EXAMPLE_access_0', 'EXAMPLE_refresh_0', CarbonImmutable::now());
    $http = Support::http(['https://mail.example.org/auth/token' => Factory::response(['error' => 'invalid_grant', 'error_description' => 'token EXAMPLE_refresh_0 was revoked'], 400)]);
    $refresher = new TokenRefresher(new TokenEndpoint($http, oauthGuard()), $store);

    expect(fn () => $refresher->accessToken('mail', 'https://mail.example.org/auth/token', 'c'))
        ->toThrow(function (ReauthRequired $e) {
            expect($e->getMessage())->not->toContain('EXAMPLE_refresh_0');
        });
    expect($store->reauth)->toBe(['mail']);

    // Not retried: the next call fails without asking the server again.
    expect(fn () => $refresher->accessToken('mail', 'https://mail.example.org/auth/token', 'c'))->toThrow(ReauthRequired::class);
    expect(count($http->recorded()))->toBe(1);
});

it('maps a granted scope without mail to MissingMailScope', function () {
    expect(fn () => TokenSet::fromResponse(tokenAnswer('EXAMPLE_a', 'EXAMPLE_r', 3600, 'openid offline_access')))->toThrow(MissingMailScope::class);
    expect(TokenSet::fromResponse(['access_token' => 'EXAMPLE_a'])->scope)->toBeNull();
});

it('keeps only a short error code of the server, never a text it chose', function (string $error, string $reason) {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $http = Support::http([
        'https://mail.example.org/auth/device' => Factory::response(Support::fixture('device-authorization.json')),
        'https://mail.example.org/auth/token' => Factory::response(['error' => $error], 400),
    ]);
    $flow = new DeviceFlow(new TokenEndpoint($http, oauthGuard()));
    $device = $flow->start(oauthServer(), 'swc1.EXAMPLE_client');
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5));

    // The token endpoint (device poll) …
    expect(fn () => $flow->poll(oauthServer(), 'swc1.EXAMPLE_client', $device))
        ->toThrow(fn (OAuthFailed $e) => expect($e->reason)->toBe($reason)->and($e->error)->toBe($reason)->and($e->getMessage())->not->toContain('@')->not->toContain(str_repeat('x', 41)));
    // … and the redirect back from the authorization endpoint.
    $code = new AuthorizationCodeFlow(new TokenEndpoint($http, oauthGuard()));
    $request = $code->begin(oauthServer(), 'tesserarr', 'https://tesserarr.example.org/admin/mail/oauth/callback');
    expect(fn () => $code->complete(oauthServer(), 'tesserarr', $request, ['state' => $request->state, 'error' => $error]))
        ->toThrow(fn (OAuthFailed $e) => expect($e->reason)->toBe($reason));
})->with([
    'a code' => ['server_error', 'server_error'],
    'an address' => ['denied for sam@example.invalid', 'unknown'],
    'too long' => [str_repeat('x', 500), 'unknown'],
    'markup' => ['<script>x</script>', 'unknown'],
]);

it('runs the authorization code flow with pkce s256 and checks the state', function () {
    $http = Support::http(['https://mail.example.org/auth/token' => Factory::response(Support::fixture('token.json'))]);
    $flow = new AuthorizationCodeFlow(new TokenEndpoint($http, oauthGuard()));
    $request = $flow->begin(oauthServer(), 'tesserarr', 'https://tesserarr.example.org/admin/mail/oauth/callback');
    parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);

    expect($query)->toMatchArray([
        'response_type' => 'code',
        'client_id' => 'tesserarr',
        'code_challenge_method' => 'S256',
        'code_challenge' => AuthorizationCodeFlow::challenge($request->codeVerifier),
        'state' => $request->state,
    ]);
    expect(fn () => $flow->complete(oauthServer(), 'tesserarr', $request, ['state' => 'forged', 'code' => 'x']))->toThrow(OAuthFailed::class, 'state_mismatch');
    expect(fn () => $flow->complete(oauthServer(), 'tesserarr', $request, ['state' => $request->state, 'error' => 'access_denied']))->toThrow(AuthorizationDenied::class);
    expect(count($http->recorded()))->toBe(0);

    $tokens = $flow->complete(oauthServer(), 'tesserarr', $request, ['state' => $request->state, 'code' => 'EXAMPLE_code']);
    expect($tokens->accessToken)->toBe('EXAMPLE_access_token_one');
    $http->assertSent(fn (Request $r) => $r['grant_type'] === 'authorization_code' && $r['code_verifier'] === $request->codeVerifier
        && $r['redirect_uri'] === 'https://tesserarr.example.org/admin/mail/oauth/callback');
    // RFC 7636 appendix B.
    expect(AuthorizationCodeFlow::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'))->toBe('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
});

it('never logs access or refresh tokens', function () {
    $tokens = new TokenSet('EXAMPLE_secret_access', 'EXAMPLE_secret_refresh', CarbonImmutable::now());
    $dump = print_r($tokens, true).var_export(json_encode((array) $tokens->__debugInfo()), true);

    expect($dump)->not->toContain('EXAMPLE_secret_access')->not->toContain('EXAMPLE_secret_refresh');

    // The package writes no log at all: no logger, no output.
    $sources = implode('', array_map('file_get_contents', glob(__DIR__.'/../src/{,*/}*.php', GLOB_BRACE) ?: []));
    expect($sources)->not->toContain('Log::')->not->toContain('logger(')->not->toContain('LoggerInterface')
        ->not->toContain('error_log(')->not->toContain('echo ');
});

// A mail server may refuse the dynamic registration of a client for the device flow. What it sends is a
// problem document (RFC 9457) without an OAuth error code, or an RFC 7591 §3.2.2 error code.
it('names a refused registration instead of "unknown"', function (int $status, string $contentType, string $body, string $reason) {
    $http = Support::http(['https://mail.example.org/auth/register' => Factory::response($body, $status, ['Content-Type' => $contentType])]);
    $registrar = new ClientRegistrar(new TokenEndpoint($http, oauthGuard()));

    expect(fn () => $registrar->register(oauthServer(), 'Tesserarr'))->toThrow(function (OAuthFailed $e) use ($reason) {
        expect($e->reason)->toBe($reason)
            ->and($e->getMessage())->not->toContain('sam@example.invalid')->not->toContain('deserialization');
    });
})->with([
    'problem document without an error code' => [400, 'application/problem+json', '{"type":"about:blank","title":"Bad Request","status":400,"detail":"JSON deserialization failed for sam@example.invalid"}', 'registration_rejected'],
    'an error code of RFC 7591' => [400, 'application/json', '{"error":"invalid_client_metadata","error_description":"The device_code grant is not available to dynamically registered clients."}', 'invalid_client_metadata'],
    'a body that is not json' => [403, 'text/html', '<html>Forbidden</html>', 'registration_rejected'],
    'a server error' => [503, 'application/problem+json', '{"status":503,"title":"Unavailable"}', 'registration_unavailable'],
    'an answer without a client id' => [201, 'application/json', '{"client_name":"Tesserarr"}', 'registration_unavailable'],
    // Any other code of the server is a refusal with the same next step, not a word the page has no text for.
    'a code the page has no text for' => [400, 'application/json', '{"error":"invalid_software_statement"}', 'registration_rejected'],
    'an unauthorized registration' => [401, 'application/json', '{"error":"invalid_token"}', 'registration_rejected'],
    'an error text that is no code' => [400, 'application/json', '{"error":"Invalid Software Statement for sam@example.invalid!"}', 'registration_rejected'],
]);

it('names the status of a token endpoint answer that has no error code', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $http = Support::http([
        'https://mail.example.org/auth/device' => Factory::response(Support::fixture('device-authorization.json')),
        'https://mail.example.org/auth/token' => Factory::response('{"status":502,"detail":"bad gateway for sam@example.invalid"}', 502, ['Content-Type' => 'application/problem+json']),
    ]);
    $flow = new DeviceFlow(new TokenEndpoint($http, oauthGuard()));
    $device = $flow->start(oauthServer(), 'swc1.EXAMPLE_client');
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(5));

    expect(fn () => $flow->poll(oauthServer(), 'swc1.EXAMPLE_client', $device))
        ->toThrow(fn (OAuthFailed $e) => expect($e->reason)->toBe('http_502')->and($e->getMessage())->not->toContain('sam@'));
});

it('keeps "unknown" only for an answer that says nothing', function () {
    expect(TokenEndpoint::error([]))->toBe('unknown')
        ->and(TokenEndpoint::error([], 0))->toBe('unknown')
        ->and(TokenEndpoint::error([], 418))->toBe('http_418')
        ->and(TokenEndpoint::error(['error' => 'access_denied'], 400))->toBe('access_denied')
        ->and(TokenEndpoint::error(['error' => ['x']], 400))->toBe('unknown');
});
