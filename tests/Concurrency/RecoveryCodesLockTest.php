<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\RecoveryCodes;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Two regenerations of one account's recovery codes must not both stay valid
| (Codex review of task 12): RecoveryCodes::regenerate() takes the account
| row first. Shown with a second connection that holds that row (a lock the
| foreign key of the insert alone would not wait for): the
| regeneration waits for it (here: gives up after the lock timeout) instead of
| deleting and inserting beside the other transaction.
*/

it('waits for the account row before it replaces the recovery codes of that account', function () {
    $user = User::factory()->withTwoFactor()->create();
    config(['database.connections.pgsql_other' => config('database.connections.pgsql')]);
    $other = DB::connection('pgsql_other');
    $other->beginTransaction();
    // FOR NO KEY UPDATE: it conflicts with the FOR UPDATE of regenerate(), not with the
    // key-share lock the foreign key of an insert takes, so only the account lock can wait here.
    $other->select('select id from users where id = ? for no key update', [$user->id]);

    try {
        DB::statement("set lock_timeout = '300ms'");
        expect(fn () => app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp'))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $other->rollBack();
        DB::statement('set lock_timeout = 0');
    }

    // Once the other transaction is gone, the account gets its set.
    expect(app(RecoveryCodes::class)->regenerate($user, 'totp', 'totp'))->toHaveCount(10)
        ->and(app(RecoveryCodes::class)->remaining($user))->toBe(10);
});
