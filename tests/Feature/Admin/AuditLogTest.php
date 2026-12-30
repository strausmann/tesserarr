<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\AccountRemoval;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Authorization\Roles;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Settings\SettingsRegistry;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

function logEntries(int $count, Actor $actor, ?User $subject = null): void
{
    foreach (range(1, $count) as $i) {
        app(AuditLogger::class)->record(AuditAction::UserLocked, $actor, $subject, ['n' => $i]);
    }
}

it('lists the newest entries first, a page as long as ui.page_size, with links to older and newer ones', function () {
    $operator = User::factory()->operator()->create(['username' => 'alice', 'display_name' => 'Alice']);
    logEntries(53, Actor::user($operator));
    app(SettingsRegistry::class)->update(['ui_page_size' => 25], Actor::cli('ops'));

    $first = $this->actingAs($operator)->get('/audit?source=ui')->assertOk();
    $first->assertInertia(fn (Assert $page) => $page
        ->component('admin/Audit')
        ->has('entries', 25)
        ->where('entries.0.context.n', 53)
        ->where('entries.0.who', 'Alice')
        ->where('entries.0.source', 'ui')
        ->where('total', 53)
        ->where('newer', null)
        ->where('older', fn ($url) => is_string($url) && str_contains($url, 'before=')));

    $older = $first->viewData('page')['props']['older'];
    $this->get($older)->assertInertia(fn (Assert $page) => $page
        ->has('entries', 25)
        ->where('entries.0.context.n', 28)
        ->where('newer', fn ($url) => is_string($url) && str_contains($url, 'after=')));
});

it('lists entries with the very same timestamp by id, newest first', function () {
    $operator = User::factory()->operator()->create();
    Date::setTestNow('2026-12-01 10:00:00');
    logEntries(4, Actor::cli('ops'));

    $this->actingAs($operator)->get('/audit?source=cli')->assertInertia(fn (Assert $page) => $page
        ->where('total', 4)
        // The precondition: one timestamp for all four, so only the id can decide the order.
        ->where('entries', fn ($entries) => collect($entries)->pluck('at')->unique()->count() === 1)
        ->where('entries', fn ($entries) => collect($entries)->pluck('context.n')->all() === [4, 3, 2, 1]));
});

it('filters by period, origin, actor and action', function () {
    $operator = User::factory()->operator()->create(['username' => 'alice']);
    logEntries(2, Actor::user($operator));
    logEntries(3, Actor::cli('ops'));
    app(AuditLogger::class)->record(AuditAction::RoleCreated, Actor::cli('ops'));
    DB::table('audit_entries')->insert([
        'action' => 'user.lock', 'actor_type' => 'cli', 'actor_label' => 'ops', 'context' => '{}', 'outcome' => 'done',
        'occurred_at' => Date::now()->subDays(10),
    ]);

    $this->actingAs($operator);
    $this->get('/audit?source=cli')->assertInertia(fn (Assert $page) => $page->where('total', 4));
    $this->get('/audit?source=cli&period=30d')->assertInertia(fn (Assert $page) => $page->where('total', 5));
    $this->get("/audit?who=user:{$operator->id}")->assertInertia(fn (Assert $page) => $page->where('total', 2));
    $this->get('/audit?q=role.create')->assertInertia(fn (Assert $page) => $page->where('total', 1));
    $this->get('/audit?period=1y')->assertSessionHasErrors('period');
});

it('filters to an account as the page of the account lists it: what it did and what was done to it', function () {
    $operator = User::factory()->operator()->create(['username' => 'alice']);
    $anna = User::factory()->create(['username' => 'anna', 'display_name' => '']);
    logEntries(1, Actor::user($anna));
    app(AuditLogger::class)->record(AuditAction::UserRenamed, Actor::user($operator), $anna);
    logEntries(1, Actor::user($operator));

    $this->actingAs($operator)->get("/audit?who=account:{$anna->id}")->assertInertia(fn (Assert $page) => $page
        ->where('total', 2)
        // The select shows what it is filtered by.
        ->where('people', fn ($people) => collect($people)->contains(fn ($person) => $person['value'] === "account:{$anna->id}" && str_contains($person['label'], 'anna'))));
    $this->get("/audit?who=user:{$anna->id}")->assertInertia(fn (Assert $page) => $page->where('total', 1));
});

it('names a person by their current username, never by an address', function () {
    $operator = User::factory()->operator()->create(['username' => 'alice', 'display_name' => '', 'email' => 'alice@example.org']);
    logEntries(1, Actor::user($operator));

    $response = $this->actingAs($operator)->get('/audit');

    $response->assertInertia(fn (Assert $page) => $page->where('entries.0.who', 'alice'));
    expect(json_encode($response->viewData('page')['props']['entries']))->not->toContain('alice@example.org');
});

it('refuses the log to a user without audit.view', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();

    $this->actingAs($friend)->getJson('/audit')->assertForbidden()->assertJsonPath('message', 'owner_lacks_permission');
});

it('names the deleted role on the log page, though the role is gone', function () {
    $operator = User::factory()->operator()->create();
    $role = Role::create(['name' => 'helpers', 'guard_name' => Roles::GUARD]);

    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::ChangeRole))->delete("/roles/{$role->id}")->assertRedirect();

    $entry = AuditEntry::query()->where('action', 'role.delete')->sole();
    expect($entry->subject_type)->toBe('role')
        ->and($entry->subject_id)->toBe($role->id)
        ->and($entry->context['role'])->toBe('helpers');

    $this->get('/audit')->assertInertia(fn (Assert $page) => $page
        ->where('entries.0.action', 'role.delete')
        ->where('entries.0.subject', 'helpers'));
});

it('answers every value of the cursors with the first page, never an error', function (string $query) {
    $operator = User::factory()->operator()->create(['username' => 'alice']);
    logEntries(3, Actor::user($operator));

    $this->actingAs($operator)->get('/audit?source=ui&'.$query)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('entries', 3));
})->with([
    'before beyond a bigint column' => ['before=9223372036854775808'],
    'after beyond a bigint column' => ['after=9223372036854775808'],
    'before the largest bigint' => ['before=9223372036854775807'],
    'negative' => ['before=-4'],
    'a word' => ['after=abc'],
    'a fraction' => ['before=1.5'],
    'page, which this list does not know' => ['page=99999999999999999999'],
]);

it('names a removed account in the filter too, and finds what it did', function () {
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->operator()->create(['username' => 'anna']);
    app(AuditLogger::class)->record(AuditAction::RoleDeleted, Actor::user($anna), null, ['role' => 'deputy']);
    app(AccountRemoval::class)->remove($anna, $operator);

    $this->actingAs($operator)->get("/audit?who=account:{$anna->id}")->assertInertia(fn (Assert $page) => $page
        ->where('people', fn ($people) => collect($people)->contains(fn ($person) => $person['value'] === "user:{$anna->id}" && $person['label'] === 'anna (removed)')
            && collect($people)->firstWhere('value', "account:{$anna->id}")['label'] === __('audit.who.involving', ['name' => 'anna (removed)'])));
    $this->actingAs($operator)->get("/audit?who=user:{$anna->id}")->assertInertia(fn (Assert $page) => $page
        ->where('total', 1)->where('entries.0.who', 'anna (removed)'));
});

it('offers an account once, even when the log says of an existing one that it was removed', function () {
    $operator = User::factory()->operator()->create();
    $anna = User::factory()->create(['username' => 'anna']);
    // What a restored or seeded log may hold: the page keys its choices by the value, so a second one breaks it.
    app(AuditLogger::class)->record(AuditAction::UserRemoved, Actor::user($operator), $anna, ['user' => 'anna']);

    $this->actingAs($operator)->get('/audit')->assertInertia(fn (Assert $page) => $page
        ->where('people', fn ($people) => collect($people)->where('value', "user:{$anna->id}")->count() === 1));
});
