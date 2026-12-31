<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\ChildLockWait;

/*
| Two roles whose names a person cannot tell apart are written at the same
| moment. The unique index knows only the same name without case, so the
| check for a look-alike has to run under a lock together with the insert.
| Here the test is the first creation: it holds the lock of the names with
| "Twin" written and not committed, and the second one asks for "Tw1n".
*/

beforeEach(function () {
    (new RolesSeeder)->run();
});

afterEach(function () {
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    DB::table('role_has_permissions')->delete();
    DB::table('roles')->delete();
    (new RolesSeeder)->run();
});

it('refuses a look-alike of a role that is committed while the request waits', function () {
    User::factory()->operator()->create(['username' => 'race-roles']);

    config(['database.connections.race_first' => config('database.connections.'.config('database.default'))]);
    $first = DB::connection('race_first');
    $first->beginTransaction();
    $first->select('select pg_advisory_xact_lock(hashtext(?))', ['roles.name']);
    $first->table('roles')->insert(['name' => 'Twin', 'guard_name' => Roles::GUARD]);

    $applicationName = 'role-name-race-'.bin2hex(random_bytes(4));
    $second = Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'PGAPPNAME' => $applicationName,
        // The barrier is bound but never reached: the creation has no barrier point.
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'operators.check',
        'TESSERARR_TEST_BARRIER_KEY' => (string) crc32('role-name-race'),
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'operators.check', 'CreateRole', 'race-roles', 'Tw1n']);

    $blocked = null;
    try {
        $blocked = ChildLockWait::until($first, $applicationName, fn () => $second->running(), 45.0);
        $first->commit();
    } finally {
        if ($first->transactionLevel() > 0) {
            $first->rollBack();
        }
        $first->disconnect();
    }

    $result = $second->wait();
    $lines = array_values(array_filter(explode("\n", trim($result->output()))));
    $payload = json_decode((string) end($lines), true);
    $childSays = sprintf('child exit %s, output: %s', var_export($result->exitCode(), true), trim($result->errorOutput()."\n".$result->output()));

    expect($blocked)->toBeNull("the second creation never waited for the first ({$blocked}); {$childSays}")
        ->and($result->successful())->toBeTrue($childSays)
        ->and($payload['result']['created'] ?? null)->toBeFalse($childSays)
        ->and($payload['result']['refused'] ?? null)->toBe(__('validation.role.confusable', ['name' => 'Twin']))
        ->and(DB::table('roles')->pluck('name')->all())->toContain('Twin')->not->toContain('Tw1n');
});
