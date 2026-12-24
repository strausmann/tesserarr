<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Middleware\LimitSatelliteAuthFailures;
use App\Http\Middleware\LimitTokenPathByAddress;
use App\Http\Throttle\AddressKey;
use App\Models\User;
use App\Privacy\PiiKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

// Issue 288 (ADR-0024, point 4): a source address stands in no cache key in clear text, and no key is a plain hash of
// it either. The cache store is the database in operation, so a key is a row anyone with the database or a backup of
// it can read; an IPv4 address has 2^32 values, so a plain hash (SHA-1, MD5, SHA-256) of it would be undone by trying
// them all. The key is an HMAC with the key of the blind index (AddressKey).

/** @return list<string> */
function cacheKeys(): array
{
    $store = Cache::store()->getStore();

    return array_keys((fn () => $this->storage)->call($store));
}

const ATTACKER = '203.0.113.77';

/**
 * Every plain form of an address that a key could hold: the address itself, and the SHA-1, MD5 and SHA-256 of it with
 * and without the prefix the framework or our limiters put in front (the route domain, the counter name, `address:`).
 *
 * @return list<string>
 */
function plainForms(string $address): array
{
    $limiters = ['login', 'setup', 'passkeys', 'invite-reserve', 'oidc-start', 'plex-start', 'header-entry', 'confirmation-guess', 'mfa-challenge', 'token-api-token'];
    $inputs = [$address, '|'.$address, 'address:'.$address, 'guest|'.$address];
    foreach ($limiters as $name) {
        foreach (['', 'address:', 'guest|', 'oidc-start:', 'plex-start:', 'header-entry:', 'mfa-challenge:guest|', 'confirmation-guess:guest|'] as $prefix) {
            $inputs[] = $name.$prefix.$address;
        }
    }

    $forms = [$address];
    foreach ($inputs as $input) {
        array_push($forms, $input, sha1($input), md5($input), hash('sha256', $input));
    }

    return array_values(array_unique($forms));
}

/** @param  list<string>  $keys */
function expectNoPlainAddress(array $keys, string $address): void
{
    expect($keys)->not->toBeEmpty();
    foreach ($keys as $key) {
        foreach (plainForms($address) as $form) {
            expect($key)->not->toContain($form);
        }
    }
}

it('is an HMAC with the key of the blind index: the key changes the result, a plain hash is not it', function () {
    $key = app(PiiKeys::class)->blindIndex;

    expect(AddressKey::of(ATTACKER))->toBe('ip:'.hash_hmac('sha256', 'address|'.ATTACKER, $key))
        ->not->toBe('ip:'.sha1(ATTACKER))
        ->not->toBe('ip:'.hash('sha256', 'address|'.ATTACKER))
        ->not->toBe(AddressKey::of('203.0.113.78'))
        ->not->toContain(ATTACKER);

    // Another key, another result: nobody without the key can compute it.
    config(['tesserarr.pii.blind_index_key' => str_repeat('k', 32)]);
    app()->forgetInstance(PiiKeys::class);

    expect(AddressKey::of(ATTACKER))->not->toBe('ip:'.hash_hmac('sha256', 'address|'.ATTACKER, $key));
});

it('treats the spellings of one source as one: an IPv4-mapped address, the case and the zeros of IPv6', function () {
    expect(AddressKey::of('::ffff:203.0.113.77'))->toBe(AddressKey::of('203.0.113.77'))
        ->and(AddressKey::of('2001:DB8::1'))->toBe(AddressKey::of('2001:db8::1'))
        ->and(AddressKey::of('2001:0db8:0:0:0:0:0:1'))->toBe(AddressKey::of('2001:db8::1'))
        ->and(AddressKey::of('203.0.113.77'))->not->toBe(AddressKey::of('203.0.113.78'));
});

it('counts an IPv6 network of 64 bits as one source: the lower half is free to choose, so it is no limit', function () {
    expect(AddressKey::of('2001:db8:1:2::1'))->toBe(AddressKey::of('2001:db8:1:2:ffff:ffff:ffff:ffff'))
        ->and(AddressKey::of('2001:db8:1:2::1'))->not->toBe(AddressKey::of('2001:db8:1:3::1'));
});

it('keeps the address out of the keys of a failed sign-in', function () {
    User::factory()->create(['username' => 'sam']);

    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->post(route('login.store'), ['login' => 'sam', 'password' => 'wrong'])->assertStatus(302);

    expectNoPlainAddress(cacheKeys(), ATTACKER);

    // The real sign-in path: the key of the account limit holds the HMAC of the address exactly once, not the HMAC of
    // an HMAC (a caller that handed over a made key would give the tests an address and the operation a key).
    $once = array_filter(cacheKeys(), fn (string $key) => str_contains($key, 'account-address:') && str_contains($key, '|'.AddressKey::of(ATTACKER).'|'));
    expect($once)->not->toBeEmpty();
});

it('counts two addresses of one private /64 as one source, and two private /64 networks as two (no exception)', function () {
    // A device on a LAN chooses the lower 64 bits freely, in a unique local network as in a public one: so the counter
    // of one /64 is shared, and one device cannot get a fresh counter by choosing another address in it.
    expect(AddressKey::of('fdec:a4f6:8139:60::1'))->toBe(AddressKey::of('fdec:a4f6:8139:60:1234:5678:9abc:def0'))
        ->and(AddressKey::of('fd7a:115c:a1e0::1'))->toBe(AddressKey::of('fd7a:115c:a1e0::2'))
        ->and(AddressKey::of('fe80::1'))->toBe(AddressKey::of('fe80::dead:beef'))
        ->and(AddressKey::of('fe80::1%eth0'))->toBe(AddressKey::of('fe80::2%eth1'))
        // A different /64 is a different source.
        ->and(AddressKey::of('fdec:a4f6:8139:60::1'))->not->toBe(AddressKey::of('fdec:a4f6:8139:61::1'))
        ->and(AddressKey::of('fe80::1'))->not->toBe(AddressKey::of('fe81::1'))
        // The loopback of IPv6 is the one address left whole.
        ->and(AddressKey::of('::1'))->not->toBe(AddressKey::of('::2'))
        // And so the counters the limiters keep: one token-path counter and one satellite lock for the /64.
        ->and(LimitTokenPathByAddress::key('fdec:a4f6:8139:60::1'))->toBe(LimitTokenPathByAddress::key('fdec:a4f6:8139:60::2'))
        ->and(LimitSatelliteAuthFailures::lockKey('fdec:a4f6:8139:60::1'))->toBe(LimitSatelliteAuthFailures::lockKey('fdec:a4f6:8139:60::2'))
        ->and(LimitTokenPathByAddress::key('fdec:a4f6:8139:60::1'))->not->toBe(LimitTokenPathByAddress::key('fdec:a4f6:8139:61::1'));
});

it('cuts a zone identifier off and maps a NAT64 address to the IPv4 address inside it', function () {
    expect(AddressKey::of('fe80::1%eth0'))->toBe(AddressKey::of('fe80::1'))
        ->and(AddressKey::of('fe80::1%eth0'))->not->toBe(AddressKey::of('fe81::1%eth0'))
        ->and(AddressKey::of('64:ff9b::198.51.100.1'))->toBe(AddressKey::of('198.51.100.1'))
        ->and(AddressKey::of('64:ff9b::cb00:7109'))->toBe(AddressKey::of('203.0.113.9'))
        ->and(AddressKey::of('64:ff9b::198.51.100.1'))->not->toBe(AddressKey::of('64:ff9b::203.0.113.9'));
});

it('keeps the address out of the keys of the guest throttles: numeric and named, the real cache keys', function () {
    $from = ['REMOTE_ADDR' => ATTACKER];

    // Numeric (`throttle:10,1,invite-redeem`, the framework would key a guest by SHA-1 of "domain|address").
    $this->withServerVariables($from)->post('/invite', ['token' => 'x']);
    // Named (`throttle:login`, `passkeys`, `invite-reserve`, `setup`: the framework hashes name and key with MD5).
    $this->withServerVariables($from)->post('/login', ['login' => 'nobody', 'password' => 'wrong']);
    $this->withServerVariables($from)->getJson('/passkeys/login/options');
    $this->withServerVariables($from)->post('/invite/reserve', ['token' => 'x']);
    $this->withServerVariables($from)->post('/setup', ['code' => 'x']);

    $keys = cacheKeys();
    expectNoPlainAddress($keys, ATTACKER);
    // The guest keys of the numeric throttle are ours: the HMAC of the address, not 40 hex digits.
    expect(array_filter($keys, fn (string $key) => str_contains($key, 'invite-redeem'.AddressKey::of(ATTACKER))))->not->toBeEmpty();
});

it('keeps the address out of the keys of the token path and of the satellite lock, and the lock still meets', function () {
    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->withToken('tsr_wrong')->getJson('/api/v1/me')->assertUnauthorized();
    foreach (range(1, LimitSatelliteAuthFailures::FAILURES) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->withToken('tsr_wrong')->postJson('/api/v1/satellite/heartbeat', [])->assertUnauthorized();
    }
    // The 11th is the lock, found again by the address: the same key on every request.
    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->withToken('tsr_wrong')->postJson('/api/v1/satellite/heartbeat', [])->assertStatus(429);

    $keys = cacheKeys();
    foreach ([
        LimitTokenPathByAddress::key(ATTACKER),
        LimitSatelliteAuthFailures::lockKey(ATTACKER),
        LimitSatelliteAuthFailures::strikeKey(ATTACKER),
        LimitSatelliteAuthFailures::lengthKey(ATTACKER),
    ] as $expected) {
        expect(array_filter($keys, fn (string $key) => str_contains($key, $expected)))->not->toBeEmpty("no counter under {$expected}");
    }
    expectNoPlainAddress($keys, ATTACKER);
});
