<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Spatie\Permission\Models\Role;
use Tests\Support\AdvisoryBarrier;
use Tests\Support\ChildLockWait;
use Tests\Support\DeadlockCounter;

/*
| Removing an account next to what happens at the same moment (ADR-0025).
*/

beforeEach(fn () => (new RolesSeeder)->run());

afterEach(function () {
    DB::table('invitations')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('users')->delete();
    Role::query()->whereNotIn('name', [Roles::OPERATOR, Roles::USER])->delete();
    (new RolesSeeder)->run();
});

function operatorsLeft(): int
{
    return DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')->where('roles.name', Roles::OPERATOR)->count();
}

/** A second connection of the test, for holding locks the removal must wait for. */
function holder(): ConnectionInterface
{
    config(['database.connections.removal_holder' => config('database.connections.'.config('database.default'))]);
    DB::purge('removal_holder');

    return DB::connection('removal_holder');
}

/** The removal of $target by $actor in a child process whose application name the test can see. */
function removalChild(string $target, string $actor): InvokedProcess
{
    return scenarioChild('RemoveAccount', $target, $actor);
}

function scenarioChild(string $scenario, string ...$arguments): InvokedProcess
{
    // The barrier is bound, as the command requires, but for a point this child never reaches.
    return Process::path(base_path())->timeout(60)->env([
        'APP_ENV' => 'testing',
        'PGAPPNAME' => 'removal-child',
        'TESSERARR_TEST_BARRIER' => 'advisory',
        'TESSERARR_TEST_BARRIER_POINT' => 'email.claim',
        'TESSERARR_TEST_BARRIER_KEY' => (string) crc32('removal-child'),
    ])->start([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', 'email.claim', $scenario, ...$arguments]);
}

it('keeps one operator when two removals each take one of the two at the same time', function () {
    Role::create(['name' => 'deputy', 'guard_name' => 'web'])->syncPermissions(Permission::values(Permission::assignableToUsers()));
    User::factory()->operator()->create(['username' => 'op-one']);
    User::factory()->operator()->create(['username' => 'op-two']);
    User::factory()->withRole('deputy')->create(['username' => 'dep-one']);
    User::factory()->withRole('deputy')->create(['username' => 'dep-two']);

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'account.remove', 'scenario' => 'RemoveAccount', 'args' => ['op-one', 'dep-one', 'hold']],
        ['point' => 'account.remove', 'scenario' => 'RemoveAccount', 'args' => ['op-two', 'dep-two', 'hold']],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and(collect($results)->pluck('result.outcome')->sort()->values()->all())->toBe(['last_operator', 'removed'])
        ->and(operatorsLeft())->toBe(1);
});

it('lets one of two operators who remove each other win, without a deadlock', function () {
    User::factory()->operator()->create(['username' => 'op-one']);
    User::factory()->operator()->create(['username' => 'op-two']);
    $before = DeadlockCounter::read();

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'account.remove', 'scenario' => 'RemoveAccount', 'args' => ['op-one', 'op-two']],
        ['point' => 'account.remove', 'scenario' => 'RemoveAccount', 'args' => ['op-two', 'op-one']],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and(collect($results)->pluck('result.outcome')->filter(fn ($outcome) => $outcome === 'removed'))->toHaveCount(1)
        ->and(operatorsLeft())->toBe(1)
        ->and(DeadlockCounter::read())->toBe($before);
});

it('takes the invitations before the accounts, the order of a redemption', function () {
    $operator = User::factory()->operator()->create(['username' => 'op-one']);
    $anna = User::factory()->withRole(Roles::USER)->create(['username' => 'anna']);
    $invitation = app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $anna)->invitation;

    // A redemption holds its invitation row and then locks the account.
    $redemption = holder();
    $redemption->beginTransaction();
    try {
        $redemption->select('select id from invitations where id = ? for update', [$invitation->id]);
        $child = removalChild('anna', 'op-one');
        expect(ChildLockWait::until($redemption, 'removal-child', fn () => $child->running(), 30))->toBeNull($child->latestOutput());

        // The removal waits for the invitation and holds no account yet: the next lock of the redemption is free at
        // once (nowait: a wait would end in a deadlock the removal retries, and nothing would show).
        $redemption->select('select id from users where id = ? for share nowait', [$anna->id]);
    } finally {
        $redemption->rollBack();
    }

    $result = $child->wait();
    expect($result->successful())->toBeTrue($result->output())
        ->and(User::query()->find($anna->id))->toBeNull();
});

it('revokes an invitation the account issues while it is being removed', function () {
    User::factory()->operator()->create(['username' => 'op-one']);
    $jo = User::factory()->operator()->create(['username' => 'jo']);

    // An invitation being issued: the account row is held, the invitation not committed yet.
    $issuing = holder();
    $issuing->beginTransaction();
    $issuing->select('select id from users where id = ? for share', [$jo->id]);
    $issuing->table('invitations')->insert([
        'token_hash' => str_repeat('a', 64), 'kind' => 'access', 'created_by_actor' => json_encode(['type' => 'user', 'id' => $jo->id, 'label' => null]),
        'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    try {
        $child = removalChild('jo', 'op-one');
        $blocked = ChildLockWait::until($issuing, 'removal-child', fn () => $child->running(), 30);
        expect($blocked)->toBeNull($child->latestOutput());
        $issuing->commit();
    } finally {
        // A holder left in its transaction would block the clean-up below for good.
        if ($issuing->transactionLevel() > 0) {
            $issuing->rollBack();
        }
    }

    $result = $child->wait();
    expect($result->successful())->toBeTrue($result->output())
        ->and(DB::table('invitations')->whereNull('revoked_at')->count())->toBe(0);
});

it('refuses when the permission to remove is taken from the actor’s role at the same moment', function () {
    Role::create(['name' => 'deputy', 'guard_name' => 'web'])->syncPermissions(Permission::values(Permission::assignableToUsers()));
    User::factory()->operator()->create(['username' => 'op-one']);
    User::factory()->withRole('deputy')->create(['username' => 'dep-one']);
    $anna = User::factory()->withRole(Roles::USER)->create(['username' => 'anna']);
    $role = Role::findByName('deputy', 'web')->getKey();
    $manage = DB::table('permissions')->where('name', Permission::UsersManage->value)->value('id');

    // A change of the role, not committed yet: its row is held, as RoleController holds it.
    $changing = holder();
    $changing->beginTransaction();
    try {
        $changing->select('select id from roles where id = ? for update', [$role]);
        $changing->table('role_has_permissions')->where('role_id', $role)->where('permission_id', $manage)->delete();
        $child = removalChild('anna', 'dep-one');
        expect(ChildLockWait::until($changing, 'removal-child', fn () => $child->running(), 30))->toBeNull($child->latestOutput());
        $changing->commit();
    } finally {
        if ($changing->transactionLevel() > 0) {
            $changing->rollBack();
        }
    }

    $result = $child->wait();
    expect($result->successful())->toBeTrue($result->output())
        ->and($result->output())->toContain('not_allowed')
        ->and(User::query()->find($anna->id))->not->toBeNull();
});

it('takes the invitation before the account when one is revoked, the order of a removal', function () {
    $operator = User::factory()->operator()->create(['username' => 'op-one']);
    $invitation = app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Access)->invitation;

    // A removal holds the invitation it will revoke and then locks the accounts, the actor among them.
    $removal = holder();
    $removal->beginTransaction();
    try {
        $removal->select('select id from invitations where id = ? for update', [$invitation->id]);
        $child = scenarioChild('RevokeInvitation', (string) $invitation->id, 'op-one');
        expect(ChildLockWait::until($removal, 'removal-child', fn () => $child->running(), 30))->toBeNull($child->latestOutput());

        // Free at once: the revocation waits for the invitation and holds no account yet.
        $removal->select('select id from users where id = ? for update nowait', [$operator->id]);
    } finally {
        $removal->rollBack();
    }

    $result = $child->wait();
    expect($result->successful())->toBeTrue($result->output())
        ->and(DB::table('invitations')->whereNotNull('revoked_at')->count())->toBe(1);
});
