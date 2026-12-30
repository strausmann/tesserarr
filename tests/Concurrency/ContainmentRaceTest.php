<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
| A lock against a redemption at the same moment (barrier
| `invitation.consume`): the redemption either finishes first, and the lock
| then contains the account, or finds its link revoked. Never a link used
| after the lock, never a deadlock (ADR-0030, rules 4 and 8).
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('identities')->delete();
    DB::table('invitations')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    (new RolesSeeder)->run();
});

it('ends the session of a sign-in that a lock crossed after the redemption', function () {
    $operator = User::factory()->withRole(Roles::OPERATOR)->create();
    $target = User::factory()->withRole(Roles::OPERATOR)->create(['username' => 'race-target']);
    $issued = app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $target);

    $key = crc32('containment-race-epoch');
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $signIn = Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'session.epoch',
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'session.epoch', 'RecoverAndSignIn', $issued->plainToken]);

    try {
        $deadline = microtime(true) + 30;
        while ((int) $lock->scalar("select count(*) from pg_locks where locktype = 'advisory' and not granted") < 1 && $signIn->running() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        // The redemption is committed, the session not yet written.
        Artisan::call('tesserarr:user:lock', ['username' => 'race-target']);
        Artisan::call('tesserarr:user:unlock', ['username' => 'race-target']);
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }

    $result = $signIn->wait();
    $lock->disconnect();
    $lines = array_values(array_filter(explode("\n", trim($result->output()))));

    expect(json_decode((string) end($lines), true)['result']['outdated'] ?? null)->toBeTrue($result->output().$result->errorOutput());
});

it('never lets a redemption and a lock cross', function (InvitationKind $kind) {
    $operator = User::factory()->withRole(Roles::OPERATOR)->create();
    $target = User::factory()->withRole(Roles::OPERATOR)->create(['username' => 'race-target']);
    $issued = $kind === InvitationKind::Recovery
        ? app(InvitationService::class)->issue(Actor::user($operator), $kind, $target)
        : app(InvitationService::class)->issue(Actor::user($target));

    $key = crc32("containment-race-{$kind->value}");
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $child = fn (string $scenario, array $args) => Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'invitation.consume',
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'invitation.consume', $scenario, ...$args]);
    $count = fn (string $sql) => (int) $lock->scalar($sql);
    $until = function (Closure $done): void {
        $deadline = microtime(true) + 30;
        while (! $done() && microtime(true) < $deadline) {
            usleep(20_000);
        }
    };

    try {
        $redeem = $child('Redeem', [$issued->plainToken, 'race-subject']);
        $until(fn () => $count("select count(*) from pg_locks where locktype = 'advisory' and not granted") >= 1);

        $lockIt = $child('LockAccount', ['race-target']);
        // Either the lock is through, or it waits for a row the redemption holds.
        $until(fn () => ! $lockIt->running() || $count("select count(*) from pg_locks where locktype <> 'advisory' and not granted") >= 1);
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }

    $redeemed = $redeem->wait();
    $locked = $lockIt->wait();
    $lock->disconnect();

    $lines = array_values(array_filter(explode("\n", trim($redeemed->output()))));
    $outcome = json_decode((string) end($lines), true)['result']['outcome'] ?? null;
    $invitation = $issued->invitation->refresh();

    expect($locked->successful())->toBeTrue($locked->output().$locked->errorOutput())
        ->and($target->refresh()->locked_at)->not->toBeNull()
        ->and($outcome)->toBeIn(['ok', InvitationNotRedeemable::class], $redeemed->output().$redeemed->errorOutput())
        ->and($invitation->redeemed_at !== null)->toBe($outcome === 'ok')
        ->and($invitation->revoked_at !== null)->toBe($outcome !== 'ok');
})->with(['access invitation of the locked account' => InvitationKind::Access, 'recovery link for it' => InvitationKind::Recovery]);
