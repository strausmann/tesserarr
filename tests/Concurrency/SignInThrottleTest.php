<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\AccountThrottle;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\AdvisoryBarrier;

/*
| The limit of an account under parallel attempts (task 11, security review
| round 1): the attempt is counted before the password is checked, so a burst
| of parallel wrong guesses gets at most the limit's number of checks against
| the account's hash. The children share the cache of the test environment
| through the database store.
*/

beforeEach(function () {
    config(['cache.default' => 'database']);
});

afterEach(function () {
    DB::table('cache')->delete();
    DB::table('users')->delete();
    // As every file here: the roles back for whatever runs next (DatabaseTruncation
    // empties them before each test; the Worker suite reads them afterwards).
    (new RolesSeeder)->run();
});

it('checks the password of an account at most the limit times in a burst of parallel attempts', function () {
    $n = AccountThrottle::PER_MINUTE + 3;
    User::factory()->create(['username' => 'sam', 'password' => Hash::make('the-right-password')]);

    $results = AdvisoryBarrier::race($n, fn (int $i) => [
        'point' => 'sign-in.count', 'scenario' => 'SignIn', 'args' => ['sam', $i % 2 === 0 ? 'sam' : 'SAM', "wrong-{$i}"],
        'env' => ['CACHE_STORE' => 'database'],
    ]);

    expect(array_column($results, 'ok'))->each->toBeTrue()
        ->and(array_sum(array_column(array_column($results, 'result'), 'own_checks')))->toBeLessThanOrEqual(AccountThrottle::PER_MINUTE)
        ->and(array_unique(array_column(array_column($results, 'result'), 'outcome')))->toBe(['refused']);
});
