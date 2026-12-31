<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Http\Middleware\RequireConfirmation;
use App\Identity\Identity;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

// The fresh confirmation of a role change has its own tests (ContainmentTest).
beforeEach(fn () => $this->withoutMiddleware(RequireConfirmation::class));

it('keeps the addresses off the list and shows them, as separate labelled fields, on the page of the account', function () {
    $operator = User::factory()->operator()->create(['username' => 'alice']);
    $friend = User::factory()->withRole(Roles::USER)->withConfirmedEmail('bob@example.org')->create(['username' => 'bob']);
    Identity::create([
        'user_id' => $friend->id, 'method' => 'oidc', 'provider_key' => 'example', 'subject' => 's-1', 'email' => 'bob@idp.example.net',
    ]);

    // The list names, gives the role and the way in; the addresses and the second factors are on the page of the account.
    $this->actingAs($operator)->get('/users')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/Users')
        ->where('users.1.username', 'bob')
        ->where('users.1.identities.0.method', 'oidc')
        ->where('users.1.identities.0.provider_key', 'example')
        ->missing('users.1.contact_email')
        ->missing('users.1.mfa')
        ->missing('users.1.identities.0.provider_email')
        ->missing('roles'));

    $this->actingAs($operator)->get("/users/{$friend->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/UserDetail')
        ->where('email.confirmed', 'bob@example.org')
        ->where('identities.0.provider_email', 'bob@idp.example.net')
        ->where('identities.0.method', 'oidc')
        ->has('roles'));

    // The provider of an OIDC entry is named by the operator's name; one that is gone has none.
    $home = oidcProvider('home');
    $erin = User::factory()->withRole(Roles::USER)->create(['username' => 'erin']);
    Identity::create(['user_id' => $erin->id, 'method' => 'oidc', 'provider_key' => $home->key(), 'subject' => 's-2']);
    Identity::create(['user_id' => $erin->id, 'method' => 'oidc', 'provider_key' => 'oidc:999999', 'subject' => 's-3']);
    $named = fn ($list) => collect($list)->where('method', 'oidc')->pluck('name')->values()->all() === ['Home', null];
    $this->actingAs($operator)->get('/users')->assertInertia(fn (Assert $page) => $page->where('users.2.identities', $named));
    $this->actingAs($operator)->get("/users/{$erin->id}")->assertInertia(fn (Assert $page) => $page->where('identities', $named));

    // An address that is not confirmed yet is not the account address (task 8a).
    $carol = User::factory()->withRole(Roles::USER)->create(['username' => 'carol', 'email' => 'carol@example.org']);
    $this->actingAs($operator)->get("/users/{$carol->id}")->assertInertia(fn (Assert $page) => $page->where('email.confirmed', null));

    $page = (string) file_get_contents(resource_path('js/pages/admin/UserDetail.svelte'));
    expect($page)->toContain("t('users.provider_email')");
});

it('lists the accounts 25 to a page, with the links to the other pages', function () {
    $operator = User::factory()->operator()->create(['username' => 'alice']);
    foreach (range(1, 30) as $n) {
        User::factory()->withRole(Roles::USER)->create(['username' => sprintf('person-%02d', $n)]);
    }

    $this->actingAs($operator)->get('/users')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('users', 25)
        ->where('pager.total', 31)
        ->where('pager.shown', 25)
        ->where('pager.newer', null)
        ->has('pager.older'));

    $this->actingAs($operator)->get('/users?page=2')->assertInertia(fn (Assert $page) => $page
        ->has('users', 6)
        ->where('pager.shown', 6)
        ->has('pager.newer')
        ->where('pager.older', null));

});

it('answers every value of the page number with a page of accounts, never an error and never an empty list', function (string $page, int $shown, int $current) {
    $operator = User::factory()->operator()->create(['username' => 'alice']);
    foreach (range(1, 30) as $n) {
        User::factory()->withRole(Roles::USER)->create(['username' => sprintf('person-%02d', $n)]);
    }

    // 31 accounts: page 1 has 25, page 2 has 6. Behind the end is the last page; nonsense is the first.
    $this->actingAs($operator)->get('/users?page='.$page)->assertOk()->assertInertia(fn (Assert $p) => $p
        ->has('users', $shown)
        ->where('pager.page', $current)
        ->where('pager.total', 31));
})->with([
    'behind the end' => ['99', 6, 2],
    'beyond a bigint column' => ['9223372036854775808', 6, 2],
    'the largest bigint' => ['9223372036854775807', 6, 2],
    'zero' => ['0', 25, 1],
    'negative' => ['-1', 25, 1],
    'a fraction' => ['1.5', 25, 1],
    'a word' => ['abc', 25, 1],
    'an exponent' => ['1e3', 25, 1],
    'empty' => ['', 25, 1],
]);

it('goes back to the page of the account after the role or the lock was changed there', function () {
    $operator = User::factory()->operator()->create();
    $other = User::factory()->operator()->create();
    $bob = User::factory()->withRole(Roles::USER)->create();
    $page = "/users/{$bob->id}";

    $this->actingAs($operator)->from($page)->put("/users/{$bob->id}/role", ['role' => Roles::OPERATOR])->assertRedirect($page);
    $this->actingAs($operator)->from($page)->post("/users/{$bob->id}/lock")->assertRedirect($page);
    $this->actingAs($operator)->from($page)->delete("/users/{$bob->id}/lock")->assertRedirect($page);
    // Without a referrer the account page is the fallback, not the list.
    $this->actingAs($operator)->put("/users/{$bob->id}/role", ['role' => Roles::USER])->assertRedirect($page);
    expect($other->exists)->toBeTrue();
});

it('tells the last-operator refusal in the language of the page, as a form answer, and in English as JSON', function () {
    $operator = User::factory()->operator()->create(['locale' => 'de']);
    $other = User::factory()->withRole(Roles::USER)->create();

    // The only operator may not be demoted by another operator: here the operator demotes themselves.
    $this->actingAs($operator)->from("/users/{$operator->id}")->put("/users/{$operator->id}/role", ['role' => Roles::USER])
        ->assertRedirect("/users/{$operator->id}")
        ->assertSessionHasErrors(['role' => __('guard.last_operator', [], 'de')]);
    expect(__('guard.last_operator', [], 'de'))->not->toBe(__('guard.last_operator', [], 'en'));

    $this->actingAs($operator)->putJson("/users/{$operator->id}/role", ['role' => Roles::USER])
        ->assertStatus(409)
        ->assertJsonPath('error', 'last_operator');
    expect($other->exists)->toBeTrue();
});

it('changes the role of a user, logs it and names both roles', function () {
    $operator = User::factory()->operator()->create();
    $friend = User::factory()->withRole(Roles::USER)->create();
    Role::create(['name' => 'helper', 'guard_name' => 'web'])->syncPermissions(['audit.view']);

    // Back to the page of the account (issue #282), not to the list.
    $this->actingAs($operator)->put("/users/{$friend->id}/role", ['role' => 'helper'])->assertRedirect("/users/{$friend->id}");

    $entry = AuditEntry::query()->where('action', 'role.assign')->sole();
    expect($friend->fresh()?->getRoleNames()->all())->toBe(['helper'])
        ->and($entry->subject_id)->toBe($friend->id)
        ->and($entry->context)->toBe(['role' => 'helper', 'previous' => [Roles::USER]]);
});

it('refuses to assign a role whose permissions the actor lacks', function () {
    Role::create(['name' => 'people', 'guard_name' => 'web'])->syncPermissions(['users.view', 'users.manage']);
    $actor = User::factory()->withRole('people')->create();
    $friend = User::factory()->withRole(Roles::USER)->create();

    $this->actingAs($actor)->putJson("/users/{$friend->id}/role", ['role' => Roles::OPERATOR])
        ->assertStatus(403)
        ->assertJsonPath('error', 'privilege_escalation');

    expect($friend->fresh()?->getRoleNames()->all())->toBe([Roles::USER]);
});

it('refuses to demote the last active operator from the web interface', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->putJson("/users/{$operator->id}/role", ['role' => Roles::USER])
        ->assertStatus(409)
        ->assertJsonPath('error', 'last_operator');

    expect($operator->fresh()?->hasRole(Roles::OPERATOR))->toBeTrue();
});

it('locks and unlocks a user and logs both', function () {
    $operator = User::factory()->operator()->create();
    $friend = User::factory()->withRole(Roles::USER)->create();

    $this->actingAs($operator)->post("/users/{$friend->id}/lock")->assertRedirect("/users/{$friend->id}");
    expect($friend->fresh()?->locked_at)->not->toBeNull();

    $this->actingAs($operator)->delete("/users/{$friend->id}/lock")->assertRedirect("/users/{$friend->id}");
    expect($friend->fresh()?->locked_at)->toBeNull()
        ->and(AuditEntry::query()->whereIn('action', ['user.lock', 'user.unlock'])->count())->toBe(2);
});

it('refuses to lock the own account', function () {
    $operator = User::factory()->operator()->create();
    User::factory()->operator()->create();

    $this->actingAs($operator)->postJson("/users/{$operator->id}/lock")
        ->assertStatus(422)
        ->assertJsonPath('error', 'cannot_lock_self');
});

it('refuses to lock an account with more permissions than the actor', function () {
    Role::create(['name' => 'people', 'guard_name' => 'web'])->syncPermissions(['users.view', 'users.manage']);
    $actor = User::factory()->withRole('people')->create();
    $operator = User::factory()->operator()->create();

    $this->actingAs($actor)->postJson("/users/{$operator->id}/lock")
        ->assertStatus(403)
        ->assertJsonPath('error', 'privilege_escalation');
});

it('signs a locked user out on the next request', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();
    $this->actingAs($friend)->get('/shared')->assertOk();

    User::query()->whereKey($friend->id)->update(['locked_at' => now()]);

    $this->get('/shared')->assertRedirect('/login');
    $this->assertGuest('web');
});

it('gives a friend the friend navigation and an operator the operator one', function (string $role, string $audience, array $has, array $lacks) {
    $user = User::factory()->withRole($role)->create();

    $this->actingAs($user)->get($audience === 'friend' ? '/shared' : '/dashboard')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('audience', $audience)
            ->where('role', $role)
            ->where('permissions', fn ($granted) => collect($has)->every(fn ($p) => collect($granted)->contains($p))
                && collect($lacks)->every(fn ($p) => ! collect($granted)->contains($p))));
})->with([
    'friend' => ['user', 'friend', ['catalog.browse', 'tokens.manage_own'], ['users.view', 'audit.view']],
    'operator' => ['operator', 'operator', ['users.view', 'audit.view', 'roles.manage'], ['satellite.execute']],
]);

it('sends a friend from the operator start page to their own', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();

    $this->actingAs($friend)->get('/dashboard')->assertRedirect('/');
    $this->get('/')->assertRedirect('/shared');
});

it('gives the release notice to operators only', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();

    config(['app.version' => '0.1.0']);

    $this->actingAs($friend)->get('/shared', [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => '0.1.0',
        'X-Inertia-Partial-Component' => 'friend/Home',
        'X-Inertia-Partial-Data' => 'release',
    ])->assertOk()->assertJsonPath('props.release', null);

    expect(Permission::administrative())->not->toContain(Permission::CatalogBrowse);
});

it('answers a refused change of an interface form with the message on the field', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->from('/users')
        ->put("/users/{$operator->id}/role", ['role' => Roles::USER])
        ->assertRedirect('/users')
        ->assertSessionHasErrors('role');
});

it('lists the sign-in identities of an account through its relation', function () {
    $user = User::factory()->create();
    $identity = Identity::create(['user_id' => $user->id, 'method' => 'plex', 'provider_key' => 'plex', 'subject' => '42']);

    expect($user->identities()->pluck('subject')->all())->toBe(['42'])
        ->and($identity->user->is($user))->toBeTrue();
});

it('gives an account one role only', function () {
    $user = User::factory()->withRole(Roles::USER)->create();

    expect(fn () => DB::transaction(fn () => $user->assignRole(Roles::OPERATOR)))
        ->toThrow(UniqueConstraintViolationException::class);
    expect($user->fresh()?->getRoleNames()->all())->toBe([Roles::USER]);
});

it('greets an account that may open nothing with a page instead of a 403', function (?string $role) {
    if ($role === 'empty') {
        Role::create(['name' => 'empty', 'guard_name' => 'web'])->syncPermissions(['tokens.manage_own']);
    }
    $user = $role === null ? User::factory()->create() : User::factory()->withRole($role)->create();

    $this->actingAs($user)->get('/dashboard')->assertRedirect('/');
    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->component('NoAccess')->where('audience', 'friend'));
})->with(['no role' => [null], 'own role without the catalogue' => ['empty']]);

it('lists the ways of an account as its own page has them: switched off ones say so, a removed password is gone', function () {
    $operator = User::factory()->operator()->create(['username' => 'alice']);
    $off = User::factory()->withRole(Roles::USER)->create(['username' => 'bob', 'password_disabled_at' => now()]);
    Identity::create(['user_id' => $off->id, 'method' => 'password', 'provider_key' => 'local', 'subject' => (string) $off->id]);
    $off->passkeys()->create(['name' => 'Key', 'credential_id' => 'b2Zm', 'credential' => []])->forceFill(['disabled_at' => now()])->save();
    $removed = User::factory()->withRole(Roles::USER)->create(['username' => 'carol', 'password' => null]);
    Identity::create(['user_id' => $removed->id, 'method' => 'password', 'provider_key' => 'local', 'subject' => (string) $removed->id]);
    $removed->passkeys()->create(['name' => 'Key', 'credential_id' => 'cmVtb3ZlZA', 'credential' => []]);

    $ways = fn (array $list) => fn ($found) => collect($found)->map(fn ($way) => [$way['method'], $way['off']])->values()->all() === $list;

    $this->actingAs($operator)->get('/users')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('users.1.identities', $ways([['password', true], ['passkey', true]]))
        ->where('users.2.identities', $ways([['passkey', false]])));
});

it('asks the database nothing per row for the ways', function () {
    $operator = User::factory()->operator()->create(['username' => 'alice']);
    $count = function () use ($operator): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($operator)->get('/users')->assertOk();
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'from "passkeys"') || str_contains($query['query'], 'from "identities"')));
    };
    User::factory()->withRole(Roles::USER)->create(['username' => 'person-1']);
    $one = $count();
    foreach (range(2, 6) as $n) {
        User::factory()->withRole(Roles::USER)->create(['username' => "person-{$n}"]);
    }

    expect($count())->toBe($one);
});
