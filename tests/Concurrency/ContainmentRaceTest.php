<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Catalog\Grant;
use App\Invitations\Invitation;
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
    DB::table('personal_access_tokens')->delete();
    DB::table('identities')->delete();
    DB::table('invitations')->delete();
    DB::table('grants')->delete();
    DB::table('media_shares')->delete();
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

it('leaves one recovery link when two are issued at the same moment', function () {
    $operator = User::factory()->withRole(Roles::OPERATOR)->create();
    $target = User::factory()->withRole(Roles::OPERATOR)->create();

    $key = crc32('containment-race-issue');
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $issue = fn () => Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'invitation.issue',
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'invitation.issue', 'IssueInvitation', 'recovery', (string) $operator->id, (string) $target->id]);

    try {
        $first = $issue();
        $second = $issue();
        // One waits at the barrier, the other behind it (or, without the lock, both at the barrier).
        $deadline = microtime(true) + 30;
        while ((int) $lock->scalar("select count(*) from pg_locks where locktype = 'advisory' and not granted") < 2 && microtime(true) < $deadline) {
            usleep(20_000);
        }
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }

    $results = [$first->wait(), $second->wait()];
    $lock->disconnect();

    expect($results[0]->successful())->toBeTrue($results[0]->output().$results[0]->errorOutput())
        ->and($results[1]->successful())->toBeTrue($results[1]->output().$results[1]->errorOutput())
        ->and(Invitation::query()->count())->toBe(2)
        ->and(Invitation::query()->open()->count())->toBe(1);
});

it('takes an invitation along that its access was issuing while being revoked', function () {
    $operator = User::factory()->withRole(Roles::OPERATOR)->create();
    $token = $operator->createToken('bot', ['invitations.create'])->accessToken;

    $key = crc32('containment-race-token');
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $issue = Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'invitation.issue',
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'invitation.issue', 'IssueInvitation', 'token', (string) $operator->id, (string) $token->getKey()]);
    $waiting = fn (string $type) => (int) $lock->scalar("select count(*) from pg_locks where locktype {$type} 'advisory' and not granted");

    try {
        $deadline = microtime(true) + 30;
        while ($waiting('=') < 1 && $issue->running() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $revoke = Process::path(base_path())->timeout(60)->env(['APP_ENV' => 'testing'])
            ->start([PHP_BINARY, 'artisan', 'tesserarr:token:revoke', (string) $token->getKey(), '--revoke-invitations']);
        $deadline = microtime(true) + 30;
        while ($revoke->running() && $waiting('<>') < 1 && microtime(true) < $deadline) {
            usleep(20_000);
        }
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }

    $issued = $issue->wait();
    $revoked = $revoke->wait();
    $lock->disconnect();

    expect($issued->successful())->toBeTrue($issued->output().$issued->errorOutput())
        ->and($revoked->successful())->toBeTrue($revoked->output().$revoked->errorOutput())
        ->and(Invitation::query()->count())->toBe(1)
        ->and(Invitation::query()->open()->count())->toBe(0);
});

it('leaves no invitation behind that the account issued while its recovery was redeemed', function (string $first) {
    $operator = User::factory()->withRole(Roles::OPERATOR)->create();
    $target = User::factory()->withRole(Roles::OPERATOR)->create();
    $recovery = app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $target);
    $point = $first === 'redemption' ? 'recovery.taken' : 'invitation.issue';

    $key = crc32("containment-race-{$first}");
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $child = fn (string $scenario, array $args) => Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => $point,
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', $point, $scenario, ...$args]);
    $until = function (Closure $done): void {
        $deadline = microtime(true) + 30;
        while (! $done() && microtime(true) < $deadline) {
            usleep(20_000);
        }
    };
    $waiting = fn (string $type) => (int) $lock->scalar("select count(*) from pg_locks where locktype {$type} 'advisory' and not granted");
    $redeemIt = fn () => $child('Redeem', [$recovery->plainToken, 'race-recovered']);
    $issueIt = fn () => $child('IssueInvitation', ['access', (string) $target->id]);

    try {
        $held = $first === 'redemption' ? $redeemIt() : $issueIt();
        $until(fn () => $waiting('=') >= 1 || ! $held->running());
        $other = $first === 'redemption' ? $issueIt() : $redeemIt();
        // Either the second one is through, or it waits for a row the first one holds.
        $until(fn () => ! $other->running() || $waiting('<>') >= 1);
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }

    $heldResult = $held->wait();
    $otherResult = $other->wait();
    $lock->disconnect();

    expect($heldResult->successful())->toBeTrue($heldResult->output().$heldResult->errorOutput())
        ->and($recovery->invitation->refresh()->redeemed_at)->not->toBeNull()
        ->and(Invitation::query()->open()->count())->toBe(0, $otherResult->output().$otherResult->errorOutput());
})->with(['redemption', 'issue']);

it('lets two accounts grant each other at the same moment, one waiting for the other', function () {
    $first = User::factory()->withRole(Roles::OPERATOR)->create();
    $second = User::factory()->withRole(Roles::OPERATOR)->create();
    $share = indexedShare(['Serien', 'Filme'], 'Crossed');

    $key = crc32('containment-race-grants');
    config(['database.connections.race_lock' => config('database.connections.'.config('database.default'))]);
    $lock = DB::connection('race_lock');
    $lock->select('select pg_advisory_lock(?)', [$key]);
    $grant = fn (User $by, User $to, string $path) => Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'grants.locked',
        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'grants.locked', 'GrantAccount', (string) $by->id, (string) $to->id, (string) $share->id, $path]);
    $waiting = fn (string $type) => (int) $lock->scalar("select count(*) from pg_locks where locktype {$type} 'advisory' and not granted");

    try {
        $one = $grant($first, $second, 'Serien');
        $two = $grant($second, $first, 'Filme');
        $deadline = microtime(true) + 30;
        while ($waiting('=') + $waiting('<>') < 2 && microtime(true) < $deadline) {
            usleep(20_000);
        }
        // One holds both accounts at the barrier, the other waits for a row: never each at the barrier with its own.
        $atBarrier = $waiting('=');
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$key]);
    }

    $results = [$one->wait(), $two->wait()];
    $lock->disconnect();

    expect($atBarrier)->toBe(1)
        ->and($results[0]->successful())->toBeTrue($results[0]->output().$results[0]->errorOutput())
        ->and($results[1]->successful())->toBeTrue($results[1]->output().$results[1]->errorOutput())
        ->and(Grant::query()->count())->toBe(2);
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
