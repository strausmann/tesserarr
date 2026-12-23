<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Middleware\NoteUntrustedProxy;
use App\Runtime\InstanceRole;
use App\Support\SelfTest\ProxyNotice;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/*
| The self-test check "proxy" (#190, N1): requests that carry X-Forwarded-For from a private peer that
| TESSERARR_TRUSTED_PROXIES does not name. What a test varies is the peer, the header and the clock; the answer is read
| from the JSON report (id, status, code), never from prose.
*/

const PRIVATE_PEER = '192.0.2.10';   // documentation range: not globally routable, like any private address
const PUBLIC_PEER = '8.8.8.8';

beforeEach(function () {
    Cache::flush();
    Date::setTestNow('2026-01-01 12:00:00');
    TrustProxies::at([]);
    config(['tesserarr.trusted_proxies' => []]);
});

afterEach(function () {
    Request::setTrustedProxies([], 0);
    Date::setTestNow();
    TrustProxies::flushState();
});

/** One request through the whole stack, from $peer; $forwarded false leaves the header out. */
function proxiedRequest(string $peer = PRIVATE_PEER, bool $forwarded = true): void
{
    $headers = $forwarded ? ['X-Forwarded-For' => '198.51.100.7'] : [];
    // The trusted list of the request before is static state of the process; each request starts without it, as
    // a new process would, so that only the middleware order (TrustProxies first) can apply it.
    Request::setTrustedProxies([], 0);
    test()->withServerVariables(['REMOTE_ADDR' => $peer])->withHeaders($headers)->get('/up')->assertOk();
}

/** $count requests, each after the pause, so each one is counted. */
function proxiedRequestsSpread(int $count, string $peer = PRIVATE_PEER): void
{
    for ($i = 0; $i < $count; $i++) {
        proxiedRequest($peer);
        Date::setTestNow(now()->addSeconds(ProxyNotice::PAUSE + 1));
    }
}

function proxyCheck(): array
{
    Artisan::call('tesserarr:selftest', ['--json' => true]);
    $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    return collect($report['checks'])->firstWhere('id', 'proxy');
}

it('warns when requests keep arriving through a proxy that is not trusted', function () {
    proxiedRequestsSpread(ProxyNotice::THRESHOLD);

    expect(proxyCheck())->toMatchArray(['status' => 'warn', 'code' => 'untrusted_proxy']);
});

it('stays quiet without any such request', function () {
    expect(proxyCheck())->toMatchArray(['status' => 'ok', 'code' => 'ok']);
});

it('stays quiet when a request carries no forwarding header', function () {
    for ($i = 0; $i < ProxyNotice::THRESHOLD; $i++) {
        proxiedRequest(forwarded: false);
        Date::setTestNow(now()->addSeconds(ProxyNotice::PAUSE + 1));
    }

    expect(proxyCheck()['status'])->toBe('ok');
});

it('does not take one request for a proxy', function () {
    proxiedRequest();
    proxiedRequest();

    expect(proxyCheck()['status'])->toBe('ok');
});

it('does not raise the notice from a public address, where any client can send the header', function () {
    proxiedRequestsSpread(ProxyNotice::THRESHOLD + 2, PUBLIC_PEER);

    expect(proxyCheck()['status'])->toBe('ok');
});

it('stays quiet when the proxy is the one that is trusted', function () {
    config(['tesserarr.trusted_proxies' => [PRIVATE_PEER]]);
    TrustProxies::at([PRIVATE_PEER]);

    proxiedRequestsSpread(ProxyNotice::THRESHOLD + 2);

    expect(proxyCheck()['status'])->toBe('ok');
});

it('counts a flood within one pause once, and so cannot raise the notice by volume', function () {
    for ($i = 0; $i < 200; $i++) {
        proxiedRequest();
    }

    expect(proxyCheck()['status'])->toBe('ok');
    // One pause key and one counter, not one key per request.
    $keys = collect(array_keys((fn () => $this->storage)->call(Cache::store('array')->getStore())))
        ->filter(fn (string $key) => str_contains($key, 'proxy-notice'));
    expect($keys)->toHaveCount(2);
});

it('lets the warning fade after the window, so it cannot stay for good', function () {
    proxiedRequestsSpread(ProxyNotice::THRESHOLD);
    expect(proxyCheck()['status'])->toBe('warn');

    Date::setTestNow(now()->addSeconds(ProxyNotice::WINDOW + 1));

    expect(proxyCheck()['status'])->toBe('ok');
});

it('starts from zero when the list of trusted proxies changes', function () {
    proxiedRequestsSpread(ProxyNotice::THRESHOLD);
    expect(proxyCheck()['status'])->toBe('warn');

    config(['tesserarr.trusted_proxies' => ['192.0.2.99']]);

    expect(proxyCheck()['status'])->toBe('ok');
});

it('keeps no address, header value or list entry in the report or in the cache', function () {
    proxiedRequestsSpread(ProxyNotice::THRESHOLD);
    Artisan::call('tesserarr:selftest', ['--json' => true]);
    $output = Artisan::output();
    $stored = json_encode((fn () => $this->storage)->call(Cache::store('array')->getStore()), JSON_THROW_ON_ERROR);

    foreach ([PRIVATE_PEER, '198.51.100.7'] as $secret) {
        expect($output)->not->toContain($secret);
        expect($stored)->not->toContain($secret);
    }
});

it('leaves the answer of the request alone when the cache fails', function () {
    $broken = Mockery::mock(CacheRepository::class);
    $broken->shouldReceive('has')->andThrow(new RuntimeException('cache down'));
    $this->app->instance(ProxyNotice::class, new ProxyNotice($broken));

    proxiedRequest();
});

it('notes nothing on a satellite', function () {
    $this->app->instance(InstanceRole::class, InstanceRole::Satellite);

    proxiedRequestsSpread(ProxyNotice::THRESHOLD);
    $this->app->instance(InstanceRole::class, InstanceRole::Central);

    expect(proxyCheck()['status'])->toBe('ok');
});

it('keeps the warning standing through 40 minutes of steady traffic and drops it a window after the last request', function () {
    $standing = [];
    for ($second = 0; $second <= 40 * 60; $second += 10) {
        proxiedRequest();
        Date::setTestNow(now()->addSeconds(10));
        // Looked at every 10 seconds from the second minute on: the notice must be there at each look.
        if ($second >= 120) {
            $standing[] = proxyCheck()['status'];
        }
    }
    expect(array_unique($standing))->toBe(['warn']);

    // The last request was 10 seconds ago and its sign was written at most PAUSE seconds before that.
    $lastRequest = now()->subSeconds(10)->getTimestamp();
    Date::setTestNow(Date::createFromTimestamp($lastRequest + ProxyNotice::WINDOW - ProxyNotice::PAUSE - 1));
    expect(proxyCheck()['status'])->toBe('warn');

    Date::setTestNow(Date::createFromTimestamp($lastRequest + ProxyNotice::WINDOW + 1));
    expect(proxyCheck()['status'])->toBe('ok');
});

it('judges an IPv4 address in its mapped IPv6 form like the IPv4 address', function (string $peer, string $status) {
    proxiedRequestsSpread(ProxyNotice::THRESHOLD + 1, $peer);

    expect(proxyCheck()['status'])->toBe($status);
})->with([
    'public' => ['::ffff:8.8.8.8', 'ok'],
    'private' => ['::ffff:192.0.2.10', 'warn'],
    'shared address space' => ['::ffff:100.64.0.5', 'warn'],
    'private, written in hex' => ['::ffff:c000:020a', 'warn'],
]);

it('costs one cache read, and no write, per request while the notice stands', function () {
    $this->app->instance(ProxyNotice::class, new ProxyNotice(Cache::store('database')));
    proxiedRequestsSpread(ProxyNotice::THRESHOLD);
    Date::setTestNow(now()->addSeconds(1));
    proxiedRequest(); // writes the sign of this pause
    DB::enableQueryLog();

    for ($i = 0; $i < 20; $i++) {
        proxiedRequest();
    }

    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $q) => str_contains($q, '"cache"'));
    expect($queries->filter(fn (string $q) => ! str_starts_with(strtolower($q), 'select'))->all())->toBe([])
        ->and($queries)->toHaveCount(20);
});

it('does not touch the cache before the answer has gone out', function () {
    $cache = Mockery::mock(CacheRepository::class);
    $cache->shouldNotReceive('has', 'add', 'put', 'increment', 'get');
    $middleware = new NoteUntrustedProxy(new ProxyNotice($cache));
    $request = Request::create('/up', 'GET', server: ['REMOTE_ADDR' => PRIVATE_PEER]);
    $request->headers->set('X-Forwarded-For', '198.51.100.7');

    $answer = $middleware->handle($request, fn () => new Response('ok'));

    expect($answer->getContent())->toBe('ok');
});
