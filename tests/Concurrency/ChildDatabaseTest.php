<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\ChildDatabase;
use Tests\Support\EnvSnapshot;

/*
| Under `pest --parallel` Laravel gives every worker its own database and switches the connection of the test
| process to it, in the configuration only. A child process (php artisan …) reads its database from the
| environment and would meet the base database, where the test's rows are not: the child "finds no user",
| "never waits" or "never reaches the barrier" (issue 141). ChildDatabase::export() puts the database of the
| connection into the environment the children inherit; TestCase::setUp() calls it for every test.
*/

beforeEach(function () {
    $this->env = new EnvSnapshot;
});

afterEach(function () {
    $this->env->restore();
});

function databaseSeenByChild(): string
{
    return trim(Process::run([PHP_BINARY, '-r', 'echo getenv("DB_DATABASE");'])->output());
}

it('hands the database of the connection to the children of a test', function () {
    // What a parallel worker looks like: the connection points at the worker's database, the environment does not.
    config(['database.connections.'.config('database.default').'.database' => 'tesserarr_test_test_3']);
    $this->env->set(['DB_DATABASE' => 'tesserarr_test']);
    expect(databaseSeenByChild())->toBe('tesserarr_test');

    ChildDatabase::export();

    expect(databaseSeenByChild())->toBe('tesserarr_test_test_3');
});

it('lets the race children of a parallel worker work on the database of that worker', function () {
    // The real thing, in a run of its own: a pest process that Laravel takes for a worker of `pest --parallel`
    // (LARAVEL_PARALLEL_TESTING, TEST_TOKEN) switches its connection to "<database>_test_<token>" and starts a race child
    // (ConfirmLockOrderTest). The child only blocks behind the test's lock when it meets that same database; on the
    // base database it ends at once and the test says so. This is what a call that is missing or in the wrong place
    // in TestCase::setUp() breaks, and a serial run cannot see it in any other way: there the connection and the
    // environment name the same database whether or not setUp() exported it.
    // A token no real worker has (workers count up from 1), so a parallel run of this suite never meets this database.
    $token = 'child'.bin2hex(random_bytes(3));
    $workerDatabase = ((string) config('database.connections.'.config('database.default').'.database')).'_test_'.$token;

    try {
        $result = Process::path(base_path())->timeout(240)->env([
            'LARAVEL_PARALLEL_TESTING' => '1',
            'TEST_TOKEN' => $token,
        ])->run([PHP_BINARY, 'vendor/bin/pest', 'tests/Concurrency/ConfirmLockOrderTest.php', '--colors=never']);
    } finally {
        DB::statement('drop database if exists "'.str_replace('"', '', $workerDatabase).'" with (force)');
    }

    expect($result->successful())->toBeTrue(trim($result->output()."\n".$result->errorOutput()));
});
