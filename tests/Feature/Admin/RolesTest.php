<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Http\Middleware\RequireConfirmation;
use App\Mfa\SecurityAction;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

/** A custom role whose permissions the operator can change. */
// The fresh confirmation of a role change has its own tests (ContainmentTest).
beforeEach(fn () => $this->withoutMiddleware(RequireConfirmation::class));

function customRole(string $name, array $permissions): Role
{
    $role = Role::create(['name' => $name, 'guard_name' => 'web']);
    $role->syncPermissions(array_map(fn (Permission $p) => $p->value, $permissions));

    return $role;
}

/** A user with roles.manage but not the whole catalogue (a "co-maintainer"). */
function coMaintainer(): User
{
    customRole('co-maintainer', [Permission::RolesManage, Permission::CatalogBrowse, Permission::AuditView]);

    return User::factory()->withRole('co-maintainer')->create();
}

it('seeds the built-in roles with their permissions', function () {
    expect(Role::findByName(Roles::OPERATOR, 'web')->permissions->pluck('name')->sort()->values()->all())
        ->toBe(collect(Permission::assignableToUsers())->map->value->sort()->values()->all())
        ->and(Role::findByName(Roles::USER, 'web')->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['catalog.browse', 'tokens.manage_own']);
});

it('refuses to change the permissions of the built-in operator role even with roles.manage', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)
        ->putJson('/roles/'.Role::findByName(Roles::OPERATOR, 'web')->id, ['permissions' => ['catalog.browse']])
        ->assertStatus(422)
        ->assertJsonPath('error', 'built_in_role_immutable');

    expect(Role::findByName(Roles::OPERATOR, 'web')->permissions)->toHaveCount(count(Permission::assignableToUsers()));
});

it('refuses to change the permissions of the built-in user role', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)
        ->putJson('/roles/'.Role::findByName(Roles::USER, 'web')->id, ['permissions' => ['audit.view']])
        ->assertStatus(422)
        ->assertJsonPath('error', 'built_in_role_immutable');
});

it('refuses to delete a built-in role', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)
        ->deleteJson('/roles/'.Role::findByName(Roles::USER, 'web')->id)
        ->assertStatus(422)
        ->assertJsonPath('error', 'built_in_role_immutable');
});

it('creates a custom role with permissions the actor holds and logs it', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)
        ->withSession(confirmedFor($operator, SecurityAction::ChangeRole))
        ->post('/roles', ['name' => 'co-maintainer', 'permissions' => ['audit.view', 'catalog.browse']])
        ->assertRedirect('/roles');

    expect(Role::findByName('co-maintainer', 'web')->permissions->pluck('name')->sort()->values()->all())->toBe(['audit.view', 'catalog.browse'])
        ->and(AuditEntry::query()->where('action', 'role.create')->count())->toBe(1);
});

it('refuses a role name of a built-in role', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)
        ->postJson('/roles', ['name' => 'Operator', 'permissions' => []])
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');
});

it('refuses a role name that looks like the name of an existing role', function (string $name) {
    $operator = User::factory()->operator()->create();
    customRole('family', [Permission::CatalogBrowse]);

    $this->actingAs($operator)
        ->postJson('/roles', ['name' => $name, 'permissions' => []])
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');
})->with([
    'a Cyrillic e in the built-in name' => "op\u{0435}rator",
    'a Cyrillic e in the other built-in name' => "us\u{0435}r",
    'Cyrillic o and a in capitals' => "\u{041E}per\u{0410}tor",
    'a zero for the capital O' => '0perator',
    'a capital I for an l' => 'FamiIy',
    'rn for m in an own name' => 'farnily',
    'the same with a capital' => 'Farnily',
    'the German label of the operator' => 'Betreiber',
    'the German label in capitals' => 'BETREIBER',
    'the German label with a Cyrillic e' => "B\u{0435}treiber",
    'the German label of the other built-in role' => 'nutzer',
]);

it('stores a role name in one form and refuses one that only differs in what cannot be seen', function (string $name) {
    $operator = User::factory()->operator()->create();
    $this->actingAs($operator)->postJson('/roles', ['name' => " Film \u{00A0} Club ", 'permissions' => []])->assertRedirect();
    expect(Role::query()->where('name', 'Film Club')->exists())->toBeTrue();

    $this->postJson('/roles', ['name' => $name, 'permissions' => []])
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');
})->with([
    'two spaces' => 'Film  Club',
    'an ideographic space' => "Film\u{3000}Club",
    'an em space and a space' => "Film\u{2003} Club",
    'fullwidth letters' => "\u{FF26}ilm Club",
]);

it('sees an own role stored with two spaces as the same name', function () {
    $operator = User::factory()->operator()->create();
    customRole('Movie  Night', [Permission::CatalogBrowse]);

    $this->actingAs($operator)->postJson('/roles', ['name' => 'Movie Night', 'permissions' => []])
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');
});

it('takes a role name that only resembles one', function (string $name) {
    $operator = User::factory()->operator()->create();
    customRole('family', [Permission::CatalogBrowse]);

    $this->actingAs($operator)->postJson('/roles', ['name' => $name, 'permissions' => []])->assertRedirect();
})->with(['families', 'Family friends', 'Familie 2', 'Family 2', 'users of the house', 'Betreiber Stellvertretung', 'Nutzer 2', "G\u{00E4}ste", 'Kids', 'Cellar']);

it('refuses to grant a permission the actor lacks through a custom role', function () {
    $actor = coMaintainer();
    $role = customRole('helper', [Permission::CatalogBrowse]);

    $this->actingAs($actor)
        ->putJson('/roles/'.$role->id, ['permissions' => ['catalog.browse', 'users.manage']])
        ->assertStatus(403)
        ->assertJsonPath('error', 'privilege_escalation')
        ->assertJsonPath('permissions', ['users.manage']);

    expect($role->fresh()?->permissions->pluck('name')->all())->toBe(['catalog.browse'])
        ->and(AuditEntry::query()->where('action', 'role.update')->where('outcome', 'denied')->count())->toBe(1);
});

it('refuses satellite.execute in a custom role', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)
        ->postJson('/roles', ['name' => 'robots', 'permissions' => ['satellite.execute']])
        ->assertStatus(422)
        ->assertJsonValidationErrors('permissions.0');
});

it('changes the permissions of a custom role and logs the difference', function () {
    $operator = User::factory()->operator()->create();
    $role = customRole('helper', [Permission::CatalogBrowse]);

    $this->actingAs($operator)
        ->put('/roles/'.$role->id, ['permissions' => ['audit.view']])
        ->assertRedirect('/roles');

    $entry = AuditEntry::query()->where('action', 'role.update')->sole();
    expect($role->fresh()?->permissions->pluck('name')->all())->toBe(['audit.view'])
        ->and($entry->context)->toBe(['role' => 'helper', 'added' => ['audit.view'], 'removed' => ['catalog.browse']]);
});

it('moves the members of a deleted custom role to the user role', function () {
    $operator = User::factory()->operator()->create();
    $role = customRole('helper', [Permission::AuditView]);
    $member = User::factory()->withRole('helper')->create();

    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::ChangeRole))->delete('/roles/'.$role->id)->assertRedirect('/roles');

    expect(Role::query()->where('name', 'helper')->exists())->toBeFalse()
        ->and($member->fresh()?->getRoleNames()->all())->toBe([Roles::USER])
        ->and(AuditEntry::query()->where('action', 'role.delete')->count())->toBe(1);
});

it('shows the catalogue, the roles and which permissions the actor may grant', function () {
    $actor = coMaintainer();

    $this->actingAs($actor)->get('/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/Roles')
        ->has('roles', 3)
        ->where('roles.0.name', Roles::OPERATOR)
        ->where('roles.0.built_in', true)
        ->where('grantable', ['roles.manage', 'catalog.browse', 'audit.view'])
        ->has('groups'));
});

it('lists satellite.execute nowhere on the page', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get('/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('groups', fn ($groups) => ! str_contains((string) json_encode($groups), 'satellite.execute')));
});

it('refuses to delete a role whose members would get permissions the actor lacks', function () {
    // The co-maintainer holds neither tokens.manage_own nor every permission
    // of the role "user"; deleting their own role would hand them both.
    $actor = coMaintainer();
    $role = Role::findByName('co-maintainer', 'web');

    $this->actingAs($actor)->deleteJson('/roles/'.$role->id)
        ->assertStatus(403)
        ->assertJsonPath('error', 'privilege_escalation')
        ->assertJsonPath('permissions', ['tokens.manage_own']);

    expect(Role::query()->where('name', 'co-maintainer')->exists())->toBeTrue()
        ->and($actor->fresh()?->getRoleNames()->all())->toBe(['co-maintainer']);
});

it('lets the actor delete an own role without members even when lacking the user permissions', function () {
    $actor = coMaintainer();
    $empty = customRole('empty', [Permission::AuditView]);

    $this->actingAs($actor)->withSession(confirmedFor($actor, SecurityAction::ChangeRole))->delete('/roles/'.$empty->id)->assertRedirect('/roles');

    expect(Role::query()->where('name', 'empty')->exists())->toBeFalse();
});
