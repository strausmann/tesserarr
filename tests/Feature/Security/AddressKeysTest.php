<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Middleware\LimitSatelliteAuthFailures;
use App\Http\Middleware\LimitTokenPathByAddress;
use App\Http\Throttle\AddressKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

// Issue 288 (ADR-0024, point 4): a source address stands in no cache key in clear text. The cache store is the
// database in operation, so a key is a row anyone with the database or a backup of it can read; an IPv4 address
// has 2^32 values, so a plain hash of it would be undone by trying them all. The key is an HMAC (AddressKey).

/** @return list<string> */
function cacheKeys(): array
{
    $store = Cache::store()->getStore();

    return array_keys((fn () => $this->storage)->call($store));
}

const ATTACKER = '203.0.113.77';

it('is an HMAC of the address that is the same for one address and differs for another', function () {
    expect(AddressKey::of(ATTACKER))->toBe(AddressKey::of(ATTACKER))
        ->not->toBe(AddressKey::of('203.0.113.78'))
        ->not->toContain(ATTACKER)
        ->not->toBe('ip:'.hash('sha256', 'address|'.ATTACKER)); // not the plain hash, which is the 2^32 guess
});

it('keeps the address out of the keys of a failed sign-in', function () {
    User::factory()->create(['username' => 'sam']);

    $this->withServerVariables(['REMOTE_ADDR' => ATTACKER])->post(route('login.store'), ['login' => 'sam', 'password' => 'wrong'])->assertStatus(302);

    expect(cacheKeys())->not->toBeEmpty();
    foreach (cacheKeys() as $key) {
        expect($key)->not->toContain(ATTACKER);
    }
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
    foreach ($keys as $key) {
        expect($key)->not->toContain(ATTACKER);
    }
});
