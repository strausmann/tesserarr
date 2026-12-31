<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Http\Middleware\RequireConfirmation;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

/*
| The page of an account offers only what the server would do (issue #284). Every answer it gets is held against the
| action itself: what it calls refused is refused, and the check on the server stays.
*/

// The fresh confirmation of a role change has its own tests (ContainmentTest).
beforeEach(fn () => $this->withoutMiddleware(RequireConfirmation::class));

function deputy(Permission ...$permissions): User
{
    Role::create(['name' => 'deputy', 'guard_name' => 'web'])
        ->syncPermissions(array_map(fn (Permission $p) => $p->value, $permissions));

    return User::factory()->withRole('deputy')->create();
}

/** Every permission of a plain user, and what a deputy of the user list holds. */
function fullDeputy(): User
{
    return deputy(...Roles::permissionsOf(Roles::USER), ...[Permission::UsersView, Permission::UsersManage, Permission::InvitationsCreate]);
}

/** @param  array<string, mixed>  $expected */
function actionsFor(User $actor, User $target, array $expected): void
{
    test()->actingAs($actor)->get("/users/{$target->id}")->assertOk()->assertInertia(function (Assert $page) use ($expected) {
        foreach ($expected as $action => $refusal) {
            $page->where("actions.{$action}", $refusal);
        }
    });
}

function send(User $actor, string $method, string $path, array $data = []): TestResponse
{
    return test()->actingAs($actor)->withHeader('X-Requested-With', 'tesserarr')->json($method, $path, $data);
}

it('refuses on the page what an account with more permissions refuses on the server', function () {
    $actor = fullDeputy();
    User::factory()->operator()->create();
    $target = User::factory()->operator()->create();

    actionsFor($actor, $target, [
        'role' => 'permissions', 'email' => 'permissions', 'lock' => 'permissions',
        'remove' => 'permissions', 'recover' => 'permissions', 'reset' => 'permissions',
    ]);
    test()->actingAs($actor)->get("/users/{$target->id}")->assertInertia(fn (Assert $page) => $page->where('removal', null));

    send($actor, 'PUT', "/users/{$target->id}/role", ['role' => 'user'])->assertForbidden();
    send($actor, 'POST', "/users/{$target->id}/lock")->assertForbidden();
    send($actor, 'DELETE', "/users/{$target->id}/email/pending")->assertForbidden();
    send($actor, 'POST', '/api/v1/app/invitations', ['user' => $target->id])->assertForbidden();
    send($actor, 'POST', "/api/v1/app/users/{$target->id}/factors/reset", ['factor' => 'totp'])->assertForbidden();
});

it('offers everything on an account the actor reaches, and only the roles the actor can give', function () {
    $actor = fullDeputy();
    $target = User::factory()->withRole(Roles::USER)->create();

    actionsFor($actor, $target, [
        'role' => null, 'email' => null, 'lock' => null, 'remove' => null, 'recover' => null, 'reset' => null,
    ]);
    test()->actingAs($actor)->get("/users/{$target->id}")->assertInertia(fn (Assert $page) => $page
        ->where('roles', fn ($roles) => collect($roles)->contains('user') && ! collect($roles)->contains('operator')));

    send($actor, 'PUT', "/users/{$target->id}/role", ['role' => 'operator'])->assertForbidden();
    test()->withSession(confirmedFor($actor, SecurityAction::RecoveryLink));
    send($actor, 'POST', '/api/v1/app/invitations', ['user' => $target->id])->assertCreated();
});

it('refuses the recovery invitation and the factor reset without the right to invite', function () {
    $actor = deputy(...Roles::permissionsOf(Roles::USER), ...[Permission::UsersView, Permission::UsersManage]);
    $target = User::factory()->withRole(Roles::USER)->create();

    actionsFor($actor, $target, ['role' => null, 'lock' => null, 'recover' => 'invitations', 'reset' => 'invitations']);

    send($actor, 'POST', '/api/v1/app/invitations', ['user' => $target->id])->assertForbidden();
    send($actor, 'POST', "/api/v1/app/users/{$target->id}/factors/reset", ['factor' => 'totp'])->assertForbidden();
});

it('keeps the role of the last operator, and neither locks nor removes it', function () {
    $operator = User::factory()->operator()->create();
    $actor = fullDeputy();

    actionsFor($operator, $operator, ['role' => 'last_operator', 'lock' => 'self', 'remove' => 'self', 'recover' => 'self', 'reset' => 'self']);
    send($operator, 'PUT', "/users/{$operator->id}/role", ['role' => 'user'])->assertStatus(409);
    // For who lacks its permissions, that is the reason.
    actionsFor($actor, $operator, ['role' => 'permissions', 'lock' => 'permissions']);

    // Somebody with every permission of the operator, without the role.
    Role::create(['name' => 'second', 'guard_name' => 'web'])->syncPermissions(array_map(fn (Permission $p) => $p->value, Permission::assignableToUsers()));
    $second = User::factory()->withRole('second')->create();
    actionsFor($second, $operator, ['role' => 'last_operator', 'lock' => 'last_operator', 'remove' => 'last_operator', 'recover' => null]);
});

it('frees all of it once there is a second operator', function () {
    $operator = User::factory()->operator()->create();
    $second = User::factory()->operator()->create();

    actionsFor($second, $operator, ['role' => null, 'lock' => null, 'remove' => null]);
});

it('says nothing about actions to who may not manage users', function () {
    $actor = deputy(Permission::UsersView);
    $target = User::factory()->withRole(Roles::USER)->create();

    test()->actingAs($actor)->get("/users/{$target->id}")->assertInertia(fn (Assert $page) => $page
        ->where('actions', null)->where('removal', null)->where('roles', []));
});
