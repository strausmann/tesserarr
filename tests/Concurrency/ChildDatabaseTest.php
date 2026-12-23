<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Tests\Support\ChildDatabase;

/*
| Under `pest --parallel` Laravel gives every worker its own database and switches the connection of the test
| process to it, in the configuration only. A child process (php artisan …) reads its database from the
| environment and would meet the base database, where the test's rows are not: the child "finds no user",
| "never waits" or "never reaches the barrier" (issue 141). ChildDatabase::export() puts the database of the
| connection into the environment the children inherit; TestCase::setUp() calls it for every test.
*/

// The test changes the environment of the whole worker: put it back, whatever it held (the next test boots from it).
beforeEach(function () {
    $this->before = [getenv('DB_DATABASE'), $_ENV['DB_DATABASE'] ?? null, $_SERVER['DB_DATABASE'] ?? null];
});

afterEach(function () {
    [$process, $env, $server] = $this->before;
    putenv($process === false ? 'DB_DATABASE' : "DB_DATABASE={$process}");
    foreach ([[&$_ENV, $env], [&$_SERVER, $server]] as [&$bag, $value]) {
        if ($value === null) {
            unset($bag['DB_DATABASE']);
        } else {
            $bag['DB_DATABASE'] = $value;
        }
    }
});

function databaseSeenByChild(): string
{
    return trim(Process::run([PHP_BINARY, '-r', 'echo getenv("DB_DATABASE");'])->output());
}

it('hands the database of the connection to the children of a test', function () {
    // What a parallel worker looks like: the connection points at the worker's database, the environment does not.
    config(['database.connections.'.config('database.default').'.database' => 'tesserarr_test_test_3']);
    putenv('DB_DATABASE=tesserarr_test');
    $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = 'tesserarr_test';
    expect(databaseSeenByChild())->toBe('tesserarr_test');

    ChildDatabase::export();

    expect(databaseSeenByChild())->toBe('tesserarr_test_test_3');
});

it('has exported the database of the connection before the test starts', function () {
    // setUp() did it: no explicit call here.
    expect(databaseSeenByChild())->toBe((string) config('database.connections.'.config('database.default').'.database'));
});

it('is called by the setUp of the base test case', function () {
    // A source check, because no behaviour test can see it in a serial run: there the connection and the environment
    // name the same database whether or not setUp() exported it. Comments are dropped before the look (a call commented
    // out must not count), but it cannot tell a call that is dead code from a live one; the parallel run of CI is what
    // shows the effect. The failure names the file.
    $file = dirname(__DIR__).'/TestCase.php';
    $code = implode('', array_map(
        fn ($token) => is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : (is_array($token) ? $token[1] : $token),
        token_get_all((string) file_get_contents($file)),
    ));

    expect($code)->toMatch('/function setUp\(\): void\s*\{\s*parent::setUp\(\);.*?ChildDatabase::export\(\);/s', "{$file} must call ChildDatabase::export() in setUp(), or children of parallel workers meet the wrong database");
});
