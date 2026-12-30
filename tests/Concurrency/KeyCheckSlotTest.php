<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\Settings;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;
use Tests\Support\Mail\TestKeys;

/*
| Two accounts with a PGP key ask for an address at the same moment, with the
| locks of the key check in the database cache, the default of an installation.
| A lock taken inside a transaction holds everybody else who wants the same one
| until the commit: the second request would not reach the barrier while the
| first waits there. The key is therefore checked before the transaction.
*/

beforeEach(function () {
    (new RolesSeeder)->run();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
});

afterEach(function () {
    foreach (['account_email_claims', 'email_confirmations', 'app_settings', 'model_has_roles', 'users', 'cache', 'cache_locks', 'jobs', 'failed_jobs'] as $table) {
        DB::table($table)->delete();
    }
    (new RolesSeeder)->run();
});

it('keeps no slot of the key check while the request holds its transaction', function () {
    [$public] = TestKeys::pair();
    foreach (['slot-alice', 'slot-bob'] as $name) {
        User::factory()->create(['username' => $name])->forceFill(['pgp_public_key' => trim($public)])->save();
    }
    $env = ['CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database'];

    // A request that waits for the other one's commit never arrives: red, not skipped.
    $results = AdvisoryBarrier::race(2, [
        ['point' => 'email.claim', 'scenario' => 'ClaimEmail', 'args' => ['slot-alice', 'alice@example.org'], 'env' => $env],
        ['point' => 'email.claim', 'scenario' => 'ClaimEmail', 'args' => ['slot-bob', 'bob@example.org'], 'env' => $env],
    ], skipWhenSlow: false);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and(array_column(array_column($results, 'result'), 'claimed'))->toBe([true, true]);
});
