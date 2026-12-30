<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Satellites\Agent\JobRunner;
use App\Satellites\Agent\LocalRoots;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| The Syncthing check on the satellite (task 19): the job names an address, the
| key is the satellite's own (TESSERARR_SATELLITE_SYNCTHING_API_KEY) and never
| leaves it; the answer is a result of the same four states as any probe.
*/

const SATELLITE_SYNCTHING_KEY = 'fixture-marker-satellite';

function syncthingRunner(?string $key = SATELLITE_SYNCTHING_KEY, ?string $url = 'http://127.0.0.1:8384'): JobRunner
{
    return new JobRunner(LocalRoots::of([]), '0.1.0', syncthingKey: $key, syncthingUrl: $url);
}

it('names syncthing_check among what it can do', function () {
    expect(JobRunner::capabilities())->toBe(['probe', 'index_scan', 'syncthing_check', 'syncthing_folders']);
});

it('checks syncthing with its own key and answers the version', function () {
    Http::fake(['*' => Http::response(['version' => 'v2.1.7', 'os' => 'linux'], 200)]);

    $outcome = syncthingRunner()->run('syncthing_check', ['base_url' => 'http://127.0.0.1:8384']);

    expect($outcome->status)->toBe('done')
        ->and($outcome->result)->toMatchArray(['state' => 'ok', 'version' => 'v2.1.7', 'error_class' => null])
        ->and($outcome->result['latency_ms'])->toBeInt()
        ->and(json_encode($outcome->result))->not->toContain(SATELLITE_SYNCTHING_KEY);
    Http::assertSent(fn (Request $r) => $r->url() === 'http://127.0.0.1:8384/rest/system/version' && $r->hasHeader('X-API-Key', SATELLITE_SYNCTHING_KEY));
});

it('reports a key that syncthing does not know as unauthorized', function (int $status) {
    Http::fake(['*' => Http::response('UPSTREAM-MARKER', $status)]);

    $outcome = syncthingRunner()->run('syncthing_check', ['base_url' => 'http://127.0.0.1:8384']);

    expect($outcome->status)->toBe('done')->and($outcome->result['state'])->toBe('unauthorized')
        ->and(json_encode($outcome->result))->not->toContain('UPSTREAM-MARKER');
})->with([401, 403]);

it('reports no key configured as unauthorized without a request', function () {
    Http::fake();

    $outcome = syncthingRunner(null)->run('syncthing_check', ['base_url' => 'http://127.0.0.1:8384']);

    expect($outcome->result)->toMatchArray(['state' => 'unauthorized', 'error_class' => 'no_key']);
    Http::assertNothingSent();
});

it('refuses a job whose address is not a plain http or https address', function (mixed $payload) {
    Http::fake();

    $outcome = syncthingRunner()->run('syncthing_check', $payload);

    expect($outcome->status)->toBe('failed')->and($outcome->result)->toBe(['error' => 'invalid_payload']);
    Http::assertNothingSent();
})->with([
    'no address' => [[]],
    'not text' => [['base_url' => ['x']]],
    'another scheme' => [['base_url' => 'ftp://127.0.0.1']],
    'userinfo' => [['base_url' => 'http://user:pw@127.0.0.1:8384']],
    'a query' => [['base_url' => 'http://127.0.0.1:8384/?x=1']],
]);

it('does not follow a redirect with its key', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'http://elsewhere.example.invalid/'])]);

    $outcome = syncthingRunner()->run('syncthing_check', ['base_url' => 'http://127.0.0.1:8384']);

    expect($outcome->result)->toMatchArray(['state' => 'unexpected', 'error_class' => 'redirected']);
    Http::assertSentCount(1);
});

// The key belongs to the Syncthing next to this satellite. The central instance names the address in the job,
// and whoever can change that address (an admin, a stolen admin session) must not be able to send the key anywhere.
it('refuses an address of another origin than its own Syncthing, and sends nothing', function (string $foreign) {
    Http::fake();

    $outcome = syncthingRunner()->run('syncthing_check', ['base_url' => $foreign]);

    expect($outcome->status)->toBe('failed')->and($outcome->result)->toBe(['error' => 'address_not_allowed'])
        ->and(json_encode($outcome))->not->toContain(SATELLITE_SYNCTHING_KEY);
    Http::assertNothingSent();
})->with([
    'another host' => 'http://attacker.example.invalid:8384',
    'another port' => 'http://127.0.0.1:9999',
    'another scheme' => 'https://127.0.0.1:8384',
    'a lookalike host' => 'http://127.0.0.1.attacker.example.invalid:8384',
]);

it('refuses every job when no Syncthing address is configured', function () {
    Http::fake();

    $outcome = syncthingRunner(SATELLITE_SYNCTHING_KEY, null)->run('syncthing_check', ['base_url' => 'http://127.0.0.1:8384']);

    expect($outcome->status)->toBe('failed')->and($outcome->result)->toBe(['error' => 'address_not_allowed']);
    Http::assertNothingSent();
});

it('accepts its own address with or without the default port and a trailing slash', function () {
    Http::fake(['*' => Http::response(['version' => 'v2.1.7'], 200)]);

    $runner = syncthingRunner(SATELLITE_SYNCTHING_KEY, 'http://syncthing.example.invalid/sync/');

    expect($runner->run('syncthing_check', ['base_url' => 'http://syncthing.example.invalid:80/sync'])->result['state'])->toBe('ok');
});

// A reverse proxy may serve other applications below the same origin: the key goes to the configured path only.
it('refuses another path of the same origin', function (string $type, string $configured, string $asked) {
    Http::fake();

    $outcome = syncthingRunner(SATELLITE_SYNCTHING_KEY, $configured)->run($type, ['base_url' => $asked]);

    expect($outcome->result)->toBe(['error' => 'address_not_allowed']);
    Http::assertNothingSent();
})->with(['syncthing_check', 'syncthing_folders'])->with([
    'below the root' => ['http://127.0.0.1:8384', 'http://127.0.0.1:8384/other'],
    'above the path' => ['http://127.0.0.1:8384/syncthing', 'http://127.0.0.1:8384'],
    'beside the path' => ['http://127.0.0.1:8384/syncthing', 'http://127.0.0.1:8384/syncthing-other'],
    'another case' => ['http://127.0.0.1:8384/syncthing', 'http://127.0.0.1:8384/Syncthing'],
]);
