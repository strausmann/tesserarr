<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
| SignInGate holds the row of the account from its read until the session is made (ADR-0037): a lock or a recovery
| that comes in between waits, and then ends that session.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('identities')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

it('makes a change of the account wait until the session is made, and the change then ends it', function () {
    $user = User::factory()->withRole(Roles::USER)->create(['username' => 'race-gate']);

    $key = crc32('sign-in-gate-lock');
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $child = fn (array $command) => Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'sign-in.locked',
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', ...$command]);
    $waiting = fn (string $type) => (int) $lock->scalar("select count(*) from pg_locks where locktype {$type} 'advisory' and not granted");

    try {
        $signIn = $child(['tesserarr:test:race', '--', 'sign-in.locked', 'EnterTheGate', (string) $user->id]);
        $deadline = microtime(true) + 30;
        while ($waiting('=') < 1 && $signIn->running() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $lockIt = $child(['tesserarr:user:lock', 'race-gate']);
        $deadline = microtime(true) + 30;
        while ($lockIt->running() && $waiting('<>') < 1 && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $waited = $lockIt->running() && $waiting('<>') >= 1;
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }

    $locked = $lockIt->wait();
    $result = $signIn->wait();
    $lock->disconnect();
    $lines = array_values(array_filter(explode("\n", trim($result->output()))));

    expect($waited)->toBeTrue()
        ->and($locked->successful())->toBeTrue($locked->output().$locked->errorOutput())
        ->and(json_decode((string) end($lines), true)['result']['outdated'] ?? null)->toBeTrue($result->output().$result->errorOutput());
});
