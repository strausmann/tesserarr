<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Invitations\InvitationService;
use App\Invitations\UsernameTaken;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
| Two names that only look alike pass the unique index, so only the lock of App\Identity\Usernames keeps them from
| being made at the same moment: the first redemption is held after its check, the second has to wait for it.
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('identities')->delete();
    DB::table('invitations')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

it('makes one of two accounts with look-alike names, whichever redeems first', function () {
    $service = app(InvitationService::class);
    $reserve = fn () => $service->reserve($service->issue(Actor::cli('test'))->plainToken, '192.0.2.1');
    [$first, $second] = [$reserve(), $reserve()];

    $key = crc32('look-alike-names');
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $complete = fn ($reservation, string $name, string $point) => Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => $point,
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', $point, 'Complete', (string) $reservation->invitationId, $reservation->kind->value, $reservation->tokenHash, $reservation->secret, (string) $reservation->accountId, $name, 'chosen']);
    $waiting = fn () => (int) $lock->scalar("select count(*) from pg_locks where locktype = 'advisory' and not granted");

    try {
        $one = $complete($first, 'alice', 'username.checked');
        $deadline = microtime(true) + 30;
        while ($waiting() < 1 && $one->running() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $two = $complete($second, 'a1ice', 'username.checked');
        // It waits for the lock of the names; without that lock it would reach the barrier too.
        $deadline = microtime(true) + 30;
        while ($waiting() < 2 && $two->running() && microtime(true) < $deadline) {
            usleep(20_000);
        }
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }

    $results = [$one->wait(), $two->wait()];
    $lock->disconnect();
    $outcome = fn ($result): ?string => json_decode((string) last(explode("\n", trim($result->output()))), true)['result']['outcome'] ?? null;

    expect($outcome($results[0]))->toBe('ok', $results[0]->output().$results[0]->errorOutput())
        ->and($outcome($results[1]))->toBe(UsernameTaken::class, $results[1]->output().$results[1]->errorOutput())
        ->and(User::query()->whereIn('username', ['alice', 'a1ice'])->count())->toBe(1);
});
