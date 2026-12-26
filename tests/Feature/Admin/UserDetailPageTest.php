<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Connections\Connection;
use App\Connections\ConnectionTester;
use App\Connections\ConnectionTestRun;
use App\Connections\TestNextConnection;
use App\Identity\Identity;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Invitations\InvalidInvitationRequest;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

/*
| The parts of the page of one account that depend on what the reader may do
| (User-Detail.dc.html, issue #284): each is decided on the server.
*/

function reader(string ...$permissions): User
{
    Role::create(['name' => 'reader', 'guard_name' => 'web'])->syncPermissions($permissions);

    return User::factory()->withRole('reader')->create();
}

it('gives the log, the shares and the removal to who may use each', function () {
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->withRole(Roles::USER)->create();
    app(AuditLogger::class)->record(AuditAction::UserRenamed, Actor::user($operator), $anna);

    $this->actingAs($operator)->get("/users/{$anna->id}")->assertInertia(fn (Assert $page) => $page
        ->has('entries', 1)
        ->where('shares.sees', 'rules')
        ->where('removal', ['invitations' => 0, 'grants' => 0, 'passkeys' => 0, 'api_accesses' => 0]));
});

it('says of every way to sign in whether it works now, by what is switched on', function () {
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->withRole(Roles::USER)->create();
    Identity::create(['user_id' => $anna->id, 'method' => 'plex', 'provider_key' => 'plex', 'subject' => '42']);
    $page = fn () => $this->actingAs($operator)->get("/users/{$anna->id}");

    // Password and passkey are on until switched off, Plex is off until switched on.
    $page()->assertInertia(fn (Assert $page) => $page
        ->where('usable', ['password' => true, 'passkey' => true])
        ->where('identities.0.usable', false));

    $settings = app(Settings::class);
    $settings->set(LoginMethodSettings::key(LoginMethod::Plex), true, Actor::console());
    $settings->set(LoginMethodSettings::key(LoginMethod::Password), false, Actor::console());
    $settings->set(LoginMethodSettings::key(LoginMethod::Passkey), false, Actor::console());

    $page()->assertInertia(fn (Assert $page) => $page
        ->where('usable', ['password' => false, 'passkey' => false])
        ->where('identities.0.usable', true));
});

it('keeps the log from who may not read it', function () {
    $anna = User::factory()->withRole(Roles::USER)->create();
    // With the permissions of the account: who lacks them may not remove it.
    $reader = reader('users.view', 'users.manage', 'grants.manage', ...array_map(fn (Permission $p) => $p->value, Roles::permissionsOf(Roles::USER)));

    $this->actingAs($reader)->get("/users/{$anna->id}")->assertInertia(fn (Assert $page) => $page
        ->where('entries', null)
        ->where('shares.sees', 'rules')
        ->has('removal.invitations'));
});

it('keeps the shares from who does not keep the rules, and the removal from who may not manage users', function () {
    $anna = User::factory()->withRole(Roles::USER)->create();
    $reader = reader('users.view', 'audit.view');

    $this->actingAs($reader)->get("/users/{$anna->id}")->assertInertia(fn (Assert $page) => $page
        ->where('shares', null)
        ->where('removal', null)
        ->has('entries'));
});

it('lists the rules that apply to the account, own and default, with the folders below, and no rule of another account', function () {
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->withRole(Roles::USER)->create();
    $bob = User::factory()->withRole(Roles::USER)->create();
    $share = indexedShare(['Kids/A', 'Kids/B', 'Docs/C', 'Other/D'], 'Media');
    grantOn($share, null, 'Kids');
    grantOn($share, $anna, 'Docs');
    grantOn($share, $bob, 'Other');

    $this->actingAs($operator)->get("/users/{$anna->id}")->assertInertia(fn (Assert $page) => $page
        ->where('shares.truncated', false)
        ->where('shares.rules', [
            ['share_id' => $share->id, 'share' => 'Media', 'path' => 'Docs', 'default' => false, 'folders' => 1],
            ['share_id' => $share->id, 'share' => 'Media', 'path' => 'Kids', 'default' => true, 'folders' => 2],
        ]));
});

it('says when an account needs no rule or sees nothing', function () {
    $operator = User::factory()->operator()->create();
    $locked = User::factory()->withRole(Roles::USER)->create(['locked_at' => now()]);
    $second = User::factory()->operator()->create();

    $this->actingAs($operator)->get("/users/{$second->id}")->assertInertia(fn (Assert $page) => $page->where('shares.sees', 'everything'));
    $this->actingAs($operator)->get("/users/{$locked->id}")->assertInertia(fn (Assert $page) => $page->where('shares.sees', 'nothing'));
});

it('counts what a removal takes and names the last operator', function () {
    $operator = User::factory()->operator()->create();
    $reader = reader(...array_map(fn (Permission $p) => $p->value, Permission::assignableToUsers()));
    $anna = User::factory()->operator()->create();
    app(InvitationService::class)->issue(Actor::user($anna));
    $anna->createToken('t', ['catalog.browse']);
    grantOn(indexedShare(['A']), $anna, 'A');
    DB::table('passkeys')->insert(['user_id' => $anna->id, 'name' => 'Phone', 'credential_id' => 'c', 'credential' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($reader)->get("/users/{$anna->id}")->assertInertia(fn (Assert $page) => $page
        ->where('removal', ['invitations' => 1, 'grants' => 1, 'passkeys' => 1, 'api_accesses' => 1])
        ->where('actions.remove', null));

    $anna->delete();
    $this->actingAs($reader)->get("/users/{$operator->id}")->assertInertia(fn (Assert $page) => $page->where('actions.remove', 'last_operator')->where('removal', null));
});

it('refuses an invitation for an account that is gone instead of failing on the database', function () {
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->withRole(Roles::USER)->create();
    $gone = clone $anna;
    DB::table('users')->where('id', $anna->id)->delete();

    expect(fn () => app(InvitationService::class)->issue(Actor::user($operator), InvitationKind::Recovery, $gone))
        ->toThrow(InvalidInvitationRequest::class);
});

it('ends a run of "test all" whose starter was removed, instead of going on as the console', function () {
    $operator = User::factory()->operator()->create();
    $connection = Connection::query()->create(['name' => 'Arr', 'slug' => 'arr', 'kind' => 'sonarr', 'base_url' => 'http://sonarr.example.invalid']);
    $run = (string) ConnectionTestRun::begin([$connection->id]);
    $job = new TestNextConnection($run, 999999, 0);

    $job->handle(app(ConnectionTester::class));

    expect(ConnectionTestRun::record())->toBeNull()
        ->and(AuditEntry::query()->where('action', 'connection.test')->count())->toBe(0)
        ->and($operator->exists)->toBeTrue();
});
