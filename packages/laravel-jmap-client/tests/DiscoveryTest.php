<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Strausmann\JmapClient\Discovery\Challenge;
use Strausmann\JmapClient\Discovery\DiscoveredSession;
use Strausmann\JmapClient\Discovery\DnsResolver;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Discovery\PinnedHost;
use Strausmann\JmapClient\Discovery\SessionLocator;
use Strausmann\JmapClient\Exceptions\DiscoveryFailed;
use Strausmann\JmapClient\Exceptions\HostNotAllowed;
use Strausmann\JmapClient\Tests\FakeDns;
use Strausmann\JmapClient\Tests\Support;

/*
| Session discovery (RFC 8620 §2.2, draft-ietf-mailmaint-pacc): PACC first,
| then SRV, then /.well-known/jmap; redirects at most three, https only, no
| private targets unless allowed. The DNS answers public addresses.
*/

function locatorFor(Factory $http, FakeDns $dns, bool $allowPrivate = false): SessionLocator
{
    return new SessionLocator($http, $dns, new HostGuard($dns, $allowPrivate));
}

function publicDns(array $srv = [], array $extra = []): FakeDns
{
    return new FakeDns([
        'example.org' => ['93.184.216.10'],
        'mail.example.org' => ['93.184.216.20'],
        ...$extra,
    ], $srv);
}

it('locates the session via well-known with redirects', function () {
    $http = Support::http([
        'https://example.org/.well-known/jmap' => Factory::response('', 301, ['Location' => 'https://mail.example.org/.well-known/jmap']),
        'mail.example.org/.well-known/jmap' => Factory::response('', 307, ['Location' => '/jmap/session']),
        'mail.example.org/jmap/session' => Factory::response(Support::fixture('session-anonymous.json')),
    ]);

    $found = locatorFor($http, publicDns())->locate('alice@Example.org');

    expect($found->source)->toBe(DiscoveredSession::WELL_KNOWN)
        ->and($found->sessionUrl)->toBe('https://mail.example.org/jmap/session')
        ->and($found->signInRequired)->toBeTrue()
        ->and($found->session?->apiUrl)->toBe('https://mail.example.org/jmap/');
    $http->assertNotSent(fn (Request $r) => $r->hasHeader('Authorization'));
});

it('prefers a pacc document over srv and well-known', function () {
    $http = Support::http([
        'ua-auto-config.example.org/.well-known/user-agent-configuration.json' => Factory::response(Support::fixture('pacc.json')),
        'mail.example.org/jmap/session' => Factory::response(Support::fixture('session-anonymous.json')),
    ]);
    $dns = publicDns(['_jmap._tcp.example.org' => [['target' => 'other.example.org', 'port' => 443, 'priority' => 0, 'weight' => 0]]], ['ua-auto-config.example.org' => ['93.184.216.30']]);

    $found = locatorFor($http, $dns)->locate('example.org');

    expect($found->source)->toBe(DiscoveredSession::PACC)
        ->and($found->issuer)->toBe('https://mail.example.org')
        ->and($found->sessionUrl)->toBe('https://mail.example.org/jmap/session');
    $http->assertNotSent(fn (Request $r) => str_contains($r->url(), 'other.example.org') || $r->url() === 'https://example.org/.well-known/jmap');
});

it('uses the srv record before well-known on the domain', function () {
    $http = Support::http([
        'ua-auto-config.example.org/*' => Factory::response('', 404),
        'mail.example.org:8443/.well-known/jmap' => Factory::response('', 307, ['Location' => '/jmap/session']),
        'mail.example.org:8443/jmap/session' => Factory::response('', 401, ['WWW-Authenticate' => 'Bearer realm="mail", resource_metadata="https://mail.example.org/.well-known/oauth-protected-resource/jmap/"']),
    ]);
    $dns = publicDns(['_jmap._tcp.example.org' => [
        ['target' => 'backup.example.org.', 'port' => 443, 'priority' => 20, 'weight' => 0],
        ['target' => 'mail.example.org.', 'port' => 8443, 'priority' => 10, 'weight' => 5],
    ]], ['ua-auto-config.example.org' => ['93.184.216.30']]);

    $found = locatorFor($http, $dns)->locate('example.org');

    expect($found->source)->toBe(DiscoveredSession::SRV)
        ->and($found->sessionUrl)->toBe('https://mail.example.org:8443/jmap/session')
        ->and($found->signInRequired)->toBeTrue()
        ->and($found->challenge?->offers('bearer'))->toBeTrue()
        ->and($found->challenge?->resourceMetadata)->toBe('https://mail.example.org/.well-known/oauth-protected-resource/jmap/');
});

it('refuses a redirect to a private address unless allowed', function () {
    $routes = [
        'https://example.org/.well-known/jmap' => Factory::response('', 302, ['Location' => 'https://intranet.example.org/jmap/session']),
        'intranet.example.org/jmap/session' => Factory::response(Support::fixture('session-anonymous.json')),
    ];
    $dns = publicDns(extra: ['intranet.example.org' => [implode('.', [10, 20, 0, 5])]]);

    expect(fn () => locatorFor(Support::http($routes), $dns)->locate('example.org'))
        ->toThrow(HostNotAllowed::class, 'private_address');

    $found = locatorFor(Support::http($routes), $dns, allowPrivate: true)->locate('example.org');
    expect($found->sessionUrl)->toBe('https://intranet.example.org/jmap/session');
});

it('refuses a redirect to plain http and stops after three redirects', function () {
    $insecure = Support::http(['example.org/.well-known/jmap' => Factory::response('', 302, ['Location' => 'http://mail.example.org/jmap/session'])]);
    expect(fn () => locatorFor($insecure, publicDns())->locate('example.org'))->toThrow(HostNotAllowed::class, 'not_https');

    $loop = Support::http(['example.org/*' => Factory::response('', 302, ['Location' => '/.well-known/jmap'])]);
    expect(fn () => locatorFor($loop, publicDns())->locate('example.org'))->toThrow(DiscoveryFailed::class, 'too_many_redirects');
    // No PACC host in the DNS, no SRV record: the request and three redirects on the domain.
    expect(count($loop->recorded()))->toBe(4);
});

it('answers not_found when no step finds a session', function () {
    $http = Support::http(['*' => Factory::response('', 404)]);

    expect(fn () => locatorFor($http, publicDns())->locate('example.org'))->toThrow(DiscoveryFailed::class, 'not_found');
});

it('refuses something that is no domain', function (string $input) {
    expect(fn () => SessionLocator::domainOf($input))->toThrow(DiscoveryFailed::class, 'invalid_domain');
})->with(['', 'alice@', 'localhost', 'http://example.org', 'exa mple.org']);

it('probes a session url the operator typed in', function () {
    $http = Support::http(['mail.example.org/jmap/session' => Factory::response(Support::fixture('session.json'))]);

    $found = locatorFor($http, publicDns())->fromUrl('https://mail.example.org/jmap/session');

    expect($found->source)->toBe(DiscoveredSession::MANUAL)->and($found->signInRequired)->toBeFalse();
    expect(fn () => locatorFor(Support::http(['*' => Factory::response('', 404)]), publicDns())->fromUrl('https://mail.example.org/x'))
        ->toThrow(DiscoveryFailed::class, 'no_session_at_url');
});

it('reads the schemes and the resource metadata of a challenge', function () {
    $challenge = Challenge::parse('Basic realm="Stalwart Server", Bearer realm="Stalwart Server", resource_metadata="https://mail.example.org/.well-known/oauth-protected-resource/jmap/"');

    expect($challenge?->schemes)->toBe(['basic', 'bearer'])
        ->and($challenge?->resourceMetadata)->toBe('https://mail.example.org/.well-known/oauth-protected-resource/jmap/')
        ->and(Challenge::parse(''))->toBeNull()
        ->and(Challenge::parse('Bearer resource_metadata=https://mail.example.org/prm')?->resourceMetadata)->toBe('https://mail.example.org/prm');
});

it('judges addresses as public or private', function (string $ip, bool $public) {
    expect(HostGuard::isPublic($ip))->toBe($public);
})->with([
    ['93.184.216.10', true],
    ['2606:2800:220:1::1', true],
    [implode('.', [10, 1, 2, 3]), false],
    [implode('.', [172, 16, 0, 1]), false],
    [implode('.', [192, 168, 1, 1]), false],
    ['127.0.0.1', false],
    ['169.254.1.1', false],
    [implode('.', [100, 64, 0, 1]), false],
    [implode('.', [100, 127, 255, 254]), false],
    ['224.0.0.1', false],
    ['::1', false],
    ['fd00::1', false],
    ['fe80::1', false],
    ['ff02::1', false],
    ['::ffff:'.implode('.', [10, 0, 0, 1]), false],
    ['not-an-ip', false],
]);

it('refuses a host name curl would rewrite, before it resolves it', function (string $url) {
    // The DNS would answer for the name as written; curl would look up another one, past the pin.
    $host = (string) parse_url($url, PHP_URL_HOST);
    $guard = new HostGuard(new FakeDns([strtolower($host) => ['93.184.216.20']]));

    expect(fn () => $guard->check($url))->toThrow(HostNotAllowed::class, 'bad_host');
})->with([
    'a percent escape' => ['https://%6dail.example.org/'],
    'a fullwidth letter' => ["https://\u{FF4D}ail.example.org/"],
    'an international name' => ["https://b\u{00FC}cher.example.org/"],
    'a control character' => ["https://mail\x01.example.org/"],
    'a space' => ['https://mail .example.org/'],
    'a trailing dot' => ['https://mail.example.org./'],
    'one number' => ['https://2130706433/'],
    'a short address' => ['https://127.1/'],
    'a hex part' => ['https://0x7f.1/'],
    'octal parts' => ['https://0177.0.0.1/'],
    'a hex last label' => ['https://mail.0x7f/'],
    'a leading hyphen' => ['https://-mail.example.org/'],
    'a leading plus' => ['https://+mail.example.org/'],
    'a star' => ['https://*.example.org/'],
    'a comma' => ['https://mail,example.org/'],
]);

it('pins an international name in its xn-- form', function () {
    $options = (new HostGuard(new FakeDns(['xn--bcher-kva.example.org' => ['93.184.216.20']])))->check('https://xn--bcher-kva.example.org/');

    expect($options['curl'][CURLOPT_RESOLVE])->toBe(['xn--bcher-kva.example.org:443:93.184.216.20']);
});

it('asks at most ten targets of the SRV records', function () {
    $records = [];
    $addresses = [];
    foreach (range(1, 50) as $i) {
        $records[] = ['target' => "t{$i}.example.org", 'port' => 443, 'priority' => $i, 'weight' => 0];
        $addresses["t{$i}.example.org"] = ['93.184.216.30'];
    }
    $http = Support::http(['*' => Factory::response('', 404)]);

    expect(fn () => locatorFor($http, publicDns(['_jmap._tcp.example.org' => $records], $addresses))->locate('example.org'))
        ->toThrow(DiscoveryFailed::class, 'not_found');
    // Ten targets and the well-known address of the domain.
    expect(count($http->recorded()))->toBe(11);
});

it('ends the whole search when its time is up, redirects and the last step included', function () {
    $records = [];
    $addresses = [];
    foreach (range(1, 10) as $i) {
        $records[] = ['target' => "t{$i}.example.org", 'port' => 443, 'priority' => $i, 'weight' => 0];
        $addresses["t{$i}.example.org"] = ['93.184.216.30'];
    }
    Carbon::setTestNow('2026-01-01 00:00:00');
    try {
        // Every answer takes ten seconds.
        $http = Support::http(['*' => function () {
            Carbon::setTestNow(Carbon::now()->addSeconds(10));

            return Factory::response('', 404);
        }]);

        expect(fn () => locatorFor($http, publicDns(['_jmap._tcp.example.org' => $records], $addresses))->locate('example.org'))
            ->toThrow(DiscoveryFailed::class, 'not_found');
        expect(count($http->recorded()))->toBe(3);
    } finally {
        Carbon::setTestNow();
    }
});

it('sends no request when the name lookup used up the time of the search', function () {
    $dns = new class implements DnsResolver
    {
        public function srv(string $name): array
        {
            return [];
        }

        public function addresses(string $host): array
        {
            Carbon::setTestNow(Carbon::now()->addSeconds(SessionLocator::SEARCH_SECONDS));

            return ['93.184.216.10'];
        }
    };
    Carbon::setTestNow('2026-01-01 00:00:00');
    try {
        $http = Support::http(['*' => Factory::response('', 404)]);

        expect(fn () => (new SessionLocator($http, $dns, new HostGuard($dns)))->locate('example.org'))->toThrow(DiscoveryFailed::class, 'not_found');
        expect(count($http->recorded()))->toBe(0);
    } finally {
        Carbon::setTestNow();
    }
});

it('refuses the spellings curl reads as an IPv4 address, past the pin', function (string $host) {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    $curl = curl_init("http://{$host}:{$port}/");
    curl_setopt_array($curl, [
        CURLOPT_RESOLVE => ["{$host}:{$port}:192.0.2.1"], CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 500, CURLOPT_TIMEOUT_MS => 500,
    ]);
    curl_exec($curl);

    // The kernel took a connection into the backlog: curl went to 127.0.0.1, not to the pinned address.
    expect(@stream_socket_accept($server, 0))->not->toBeFalse()
        ->and(PinnedHost::accepts($host))->toBeFalse();
    fclose($server);
})->with(['2130706433', '127.1', '0x7f.1', '0177.0.0.1', '0x7f000001', '017700000001']);

it('takes a canonical address and names with digits in front of the last label', function (string $host) {
    expect(PinnedHost::accepts($host))->toBeTrue();
})->with(['127.0.0.1', '[2001:db8::1]', '1.example.org', 'mail.example.a1']);

it('refuses a number as the last label in any writing', function (string $host) {
    expect(PinnedHost::accepts($host))->toBeFalse();
})->with(['0X7F000001', 'mail.example.7', 'mail.0x']);

it('refuses everything that is no host name, what CURLOPT_RESOLVE would read above all', function (string $host) {
    expect(PinnedHost::accepts($host))->toBeFalse();
    expect(fn () => PinnedHost::entry($host, 443, ['93.184.216.20']))->toThrow(InvalidArgumentException::class);
})->with([
    'removes an entry' => ['-mail.example.org'],
    'adds a passing entry' => ['+mail.example.org'],
    'a wildcard' => ['*'],
    'a port' => ['mail.example.org:443'],
    'a second address' => ['mail.example.org,other.example.org'],
    'a hyphen at the end of a label' => ['mail-.example.org'],
    'a hyphen at the start of a later label' => ['mail.-example.org'],
    'an empty label' => ['mail..example.org'],
    'a trailing dot' => ['mail.example.org.'],
    'a label too long' => [str_repeat('a', 64).'.example.org'],
    'a name too long' => [implode('.', array_fill(0, 4, str_repeat('a', 63)))],
]);

// Container names carry underscores. Allowed because curl hands such a name on as it is: see the next test.
it('takes underscores in a label, also in a single label', function (string $host) {
    expect(PinnedHost::accepts($host))->toBeTrue()
        ->and(PinnedHost::entry($host, 443, ['93.184.216.20']))->toBe("{$host}:443:93.184.216.20");
})->with(['my_auth', 'My_Auth', 'mail_1.example.org', '_auth.example.org', 'auth_.example.org', 'mail.ex_ample']);

it('sends a name with an underscore unchanged over the pin, as Host header and as SNI', function (string $host) {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    $sent = function (string $scheme) use ($server, $port, $host): string {
        $curl = curl_init("{$scheme}://{$host}:{$port}/");
        curl_setopt_array($curl, [
            CURLOPT_RESOLVE => [PinnedHost::entry(strtolower($host), $port, ['127.0.0.1'])], CURLOPT_PROXY => '',
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 500, CURLOPT_TIMEOUT_MS => 500,
        ]);
        curl_exec($curl);
        $connection = stream_socket_accept($server, 1);
        stream_set_timeout($connection, 1);
        $bytes = (string) fread($connection, 4096);
        fclose($connection);

        return $bytes;
    };

    // The pin led here although no resolver knows the name, and the name arrives as written. Host and SNI are
    // compared without case, as every server reads them.
    expect(strtolower($sent('http')))->toContain('host: '.strtolower($host).':'.$port)
        ->and(strtolower($sent('https')))->toContain(strtolower($host));
    fclose($server);
})->with(['my_auth', 'My_Auth', 'mail_1.example.invalid', '_auth.example.invalid']);

it('takes the longest label and the longest name DNS has', function () {
    $label = str_repeat('a', 63);

    expect(PinnedHost::accepts($label.'.example.org'))->toBeTrue()
        ->and(PinnedHost::accepts("{$label}.{$label}.{$label}.".str_repeat('a', 61)))->toBeTrue()
        ->and(PinnedHost::accepts('xn--bcher-kva.Example.ORG'))->toBeTrue();
});

it('pins the request to the addresses it checked', function () {
    $options = (new HostGuard(new FakeDns(['mail.example.org' => ['93.184.216.20', '2606:2800:220:1::20']])))->check('https://mail.example.org/jmap/session');

    expect($options['curl'][CURLOPT_RESOLVE])->toBe(['mail.example.org:443:93.184.216.20,[2606:2800:220:1::20]']);
    expect(fn () => (new HostGuard(new FakeDns))->check('https://user:pw@mail.example.org/'))->toThrow(HostNotAllowed::class, 'credentials_in_url');
    expect(fn () => (new HostGuard(new FakeDns))->check('https://unknown.example.org/'))->toThrow(HostNotAllowed::class, 'unresolvable');
});
