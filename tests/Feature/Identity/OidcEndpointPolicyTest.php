<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\Oidc\GuardedOidcClient;
use App\Identity\Oidc\HostResolver;
use App\Identity\Oidc\OidcEndpointPolicy;
use App\Identity\Oidc\OidcTransportFailed;
use App\Identity\Oidc\ProviderAddressRefused;
use GuzzleHttp\Psr7\Request;

/*
| The addresses of an OIDC provider the server connects to (task 13, SSRF):
| https only, no user info, no private, loopback, link-local or CGNAT target,
| unless the host name is listed in TESSERARR_OIDC_PRIVATE_HOSTS by whoever
| runs the container. Resolved through a fake resolver: no network.
*/

/** A policy whose resolver answers from $records (host => addresses). */
function policyWith(array $records): OidcEndpointPolicy
{
    $resolver = new class($records) implements HostResolver
    {
        public function __construct(private array $records) {}

        public function resolve(string $host): array
        {
            return $this->records[$host] ?? [];
        }
    };
    app()->instance(HostResolver::class, $resolver);

    return new OidcEndpointPolicy($resolver);
}

function refusal(callable $call): ?string
{
    try {
        $call();
    } catch (ProviderAddressRefused $refused) {
        return $refused->reason;
    }

    return null;
}

it('refuses addresses that are no plain https url', function (string $url, string $reason) {
    expect(refusal(fn () => policyWith([])->checkSyntax($url)))->toBe($reason);
})->with([
    ['http://idp.example.org/', ProviderAddressRefused::NOT_HTTPS],
    ['ftp://idp.example.org/', ProviderAddressRefused::NOT_HTTPS],
    ['https://user:pw@idp.example.org/', ProviderAddressRefused::MALFORMED],
    ['https://idp.example.org/#fragment', ProviderAddressRefused::MALFORMED],
    ['idp.example.org', ProviderAddressRefused::MALFORMED],
    ['https:///path', ProviderAddressRefused::MALFORMED],
    ['https://idp.example.org\\@evil.example.net/', ProviderAddressRefused::MALFORMED],
    // A trailing dot: curl would connect to another name than the pinned one (Codex review).
    ['https://idp.example.org./token', ProviderAddressRefused::MALFORMED],
    // curl rewrites these and asks DNS for the result, past the pin: refused here, not only by Guzzle.
    'a percent escape' => ['https://%69dp.example.org/', ProviderAddressRefused::MALFORMED],
    'a fullwidth letter' => ["https://\u{FF49}dp.example.org/", ProviderAddressRefused::MALFORMED],
    'an international name' => ["https://b\u{00FC}cher.example.org/", ProviderAddressRefused::MALFORMED],
    'a control character' => ["https://idp\x01.example.org/", ProviderAddressRefused::MALFORMED],
    'a space' => ['https://idp .example.org/', ProviderAddressRefused::MALFORMED],
    'one number' => ['https://2130706433/', ProviderAddressRefused::MALFORMED],
    'a short address' => ['https://127.1/', ProviderAddressRefused::MALFORMED],
    'a hex part' => ['https://0x7f.1/', ProviderAddressRefused::MALFORMED],
    'octal parts' => ['https://0177.0.0.1/', ProviderAddressRefused::MALFORMED],
    'a leading hyphen' => ['https://-idp.example.org/', ProviderAddressRefused::MALFORMED],
]);

it('takes an international name in its xn-- form', function () {
    expect(policyWith([])->checkSyntax('https://xn--bcher-kva.example.org/')['host'])->toBe('xn--bcher-kva.example.org');
});

it('refuses an issuer that is an address of the own network', function (string $url) {
    expect(refusal(fn () => policyWith([])->checkSyntax($url)))->toBe(ProviderAddressRefused::PRIVATE_ADDRESS);
})->with([
    'https://127.0.0.1/', 'https://'.implode('.', [10, 0, 0, 5]).'/', 'https://'.implode('.', [172, 16, 1, 1]).'/', 'https://'.implode('.', [192, 168, 1, 1]).'/',
    'https://169.254.169.254/latest/', 'https://'.implode('.', [100, 100, 1, 1]).'/', 'https://[::1]/', 'https://[fd00::1]/',
    'https://[fe80::1]/', 'https://[::ffff:'.implode('.', [10, 0, 0, 1]).']/', 'https://0.0.0.0/', 'https://224.0.0.1/',
]);

it('refuses a host name that resolves to a private address', function (array $addresses) {
    $policy = policyWith(['idp.example.org' => $addresses]);

    expect(refusal(fn () => $policy->resolve('https://idp.example.org/')))->toBe(ProviderAddressRefused::PRIVATE_ADDRESS);
})->with([
    [[implode('.', [10, 0, 0, 5])]],
    [['127.0.0.1']],
    [[implode('.', [100, 64, 0, 1])]],
    // One public and one private answer: refused as a whole.
    [['93.184.216.34', implode('.', [192, 168, 0, 10])]],
    [['2001:4860::1', 'fd12:3456::1']],
]);

it('connects to a private host only when it is listed by name', function () {
    config(['tesserarr.oidc.private_hosts' => ['auth.home.example']]);
    $policy = policyWith(['auth.home.example' => [implode('.', [192, 168, 0, 10])], 'other.home.example' => [implode('.', [192, 168, 0, 11])]]);

    expect($policy->resolve('https://auth.home.example/application/o/x/'))->toBe(['host' => 'auth.home.example', 'port' => 443, 'ip' => implode('.', [192, 168, 0, 10])])
        ->and(refusal(fn () => $policy->resolve('https://other.home.example/')))->toBe(ProviderAddressRefused::PRIVATE_ADDRESS)
        // An address literal is never on the list.
        ->and(refusal(fn () => $policy->checkSyntax('https://'.implode('.', [192, 168, 0, 10]).'/')))->toBe(ProviderAddressRefused::PRIVATE_ADDRESS);
});

it('takes a provider whose name has an underscore, as container names do', function (string $written, string $listed) {
    config(['tesserarr.oidc.private_hosts' => [$listed]]);
    $policy = policyWith([$listed => [implode('.', [192, 168, 0, 10])]]);

    expect($policy->resolve("https://{$written}/application/o/x/"))->toBe(['host' => $listed, 'port' => 443, 'ip' => implode('.', [192, 168, 0, 10])])
        // A trailing dot stays refused: the name looked up and pinned would not be the one sent.
        ->and(refusal(fn () => $policy->checkSyntax("https://{$written}./")))->toBe(ProviderAddressRefused::MALFORMED);
})->with([['auth_server', 'auth_server'], ['Auth_Server', 'auth_server'], ['my_auth.home.example', 'my_auth.home.example']]);

it('refuses a host that does not resolve and pins a public one', function () {
    $policy = policyWith(['idp.example.org' => ['93.184.216.34']]);

    expect(refusal(fn () => $policy->resolve('https://nowhere.example.org/')))->toBe(ProviderAddressRefused::UNRESOLVED)
        ->and($policy->resolve('https://idp.example.org:8443/x'))->toBe(['host' => 'idp.example.org', 'port' => 8443, 'ip' => '93.184.216.34']);
});

it('sends no request to a refused address', function () {
    $policy = policyWith(['idp.example.org' => ['127.0.0.1']]);
    $client = new GuardedOidcClient($policy);

    expect(fn () => $client->sendRequest(new Request('GET', 'https://idp.example.org/.well-known/openid-configuration')))
        ->toThrow(OidcTransportFailed::class, 'private_address');
});

it('refuses a discovery document whose server endpoints are not https', function (string $endpoint) {
    $provider = oidcProvider(discovery: [$endpoint => 'http://idp-home.example.org/'.$endpoint]);

    $this->post(route('oidc.start', ['provider' => $provider->slug]))->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
})->with(['authorization_endpoint', 'token_endpoint', 'jwks_uri']);

// Task review M4: the connection goes to exactly the address the policy
// checked, not to a second DNS answer. The host below exists in no DNS
// (".invalid", RFC 6761): only the pinned address (CURLOPT_RESOLVE) leads
// curl to the local listener; without the pin, curl resolves the name itself,
// fails, and the listener sees no connection.
it('connects to the address it checked, not to a second dns answer', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    expect($server)->not->toBeFalse();
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    config(['tesserarr.oidc.private_hosts' => ['idp.tesserarr-pin.invalid'], 'tesserarr.oidc.connect_timeout' => 1, 'tesserarr.oidc.timeout' => 1]);
    $client = new GuardedOidcClient(policyWith(['idp.tesserarr-pin.invalid' => ['127.0.0.1']]));

    // The listener never answers the TLS handshake: the request fails either way.
    expect(fn () => $client->sendRequest(new Request('GET', 'https://idp.tesserarr-pin.invalid:'.$port.'/.well-known/openid-configuration')))
        ->toThrow(OidcTransportFailed::class);

    // The kernel accepted the connection into the backlog when curl connected to the pinned address.
    $accepted = @stream_socket_accept($server, 0);
    expect($accepted)->not->toBeFalse();
    fclose($server);
});

// Rereview N2: a proxy from the environment (HTTPS_PROXY and its relatives,
// read by Guzzle and libcurl) would carry the request past the checked
// address. The variables are set for these tests only and restored after.
describe('with a proxy in the environment', function () {
    $names = ['HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy', 'NO_PROXY', 'no_proxy'];

    beforeEach(function () use ($names) {
        $this->proxy = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        expect($this->proxy)->not->toBeFalse();
        $address = 'http://'.stream_socket_get_name($this->proxy, false);

        $this->savedEnv = [];
        foreach ($names as $name) {
            $this->savedEnv[$name] = [getenv($name), $_SERVER[$name] ?? null, $_ENV[$name] ?? null];
            $value = str_contains(strtolower($name), 'no_proxy') ? null : $address;
            if ($value === null) {
                putenv($name);
                unset($_SERVER[$name], $_ENV[$name]);
            } else {
                putenv($name.'='.$value);
                $_SERVER[$name] = $_ENV[$name] = $value;
            }
        }
    });

    afterEach(function () {
        foreach ($this->savedEnv as $name => [$env, $server, $envArray]) {
            $env === false ? putenv($name) : putenv($name.'='.$env);
            if ($server === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }
            if ($envArray === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $envArray;
            }
        }
        fclose($this->proxy);
    });

    it('still connects straight to the checked address', function () {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        expect($server)->not->toBeFalse();
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        config(['tesserarr.oidc.private_hosts' => ['idp.tesserarr-pin.invalid'], 'tesserarr.oidc.connect_timeout' => 1, 'tesserarr.oidc.timeout' => 1]);
        $client = new GuardedOidcClient(policyWith(['idp.tesserarr-pin.invalid' => ['127.0.0.1']]));

        expect(fn () => $client->sendRequest(new Request('GET', 'https://idp.tesserarr-pin.invalid:'.$port.'/.well-known/openid-configuration')))
            ->toThrow(OidcTransportFailed::class);

        // The pinned address got the connection, the proxy none.
        expect(@stream_socket_accept($server, 0))->not->toBeFalse()
            ->and(@stream_socket_accept($this->proxy, 0))->toBeFalse();
        fclose($server);
    });
});

it('pins ipv4 and ipv6 addresses in the form curl expects', function (string $host, int $port, string $ip, string $entry) {
    expect(GuardedOidcClient::resolveEntry($host, $port, $ip))->toBe($entry);
})->with([
    'ipv4' => ['idp.example.org', 443, '203.0.113.7', 'idp.example.org:443:203.0.113.7'],
    'ipv6' => ['idp.example.org', 8443, '2001:db8::7', 'idp.example.org:8443:[2001:db8::7]'],
    'ipv6 literal host' => ['[2001:db8::7]', 443, '2001:db8::7', '2001:db8::7:443:[2001:db8::7]'],
]);
