<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Audit\AuditPresenter;
use App\Authorization\Permission;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

/*
| Account ids are sequential (ADR-0038). Who does not see the accounts
| (`users.view`) must not learn whether an id is taken: on every route that
| names an account, an unknown one and one the actor may not act on get the
| same answer, found the same way.
*/

/** @return list<Route> every registered route with an account in its path, of the pages and of both APIs */
function accountRoutes(): array
{
    return array_values(array_filter(
        RouteFacade::getRoutes()->getRoutes(),
        fn (Route $route) => in_array('user', $route->parameterNames(), true),
    ));
}

/** @return array{0: TestResponse, 1: int} the answer and the number of queries it took */
function askAbout(Route $route, User $actor, int $id): array
{
    $method = (string) collect($route->methods())->first(fn (string $m) => $m !== 'HEAD');
    app('auth')->forgetGuards();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = test()->actingAs($actor, 'web')->withHeader('X-Requested-With', 'tesserarr')
        ->json($method, '/'.str_replace('{user}', (string) $id, $route->uri()));
    DB::disableQueryLog();

    return [$response, count(DB::getQueryLog())];
}

beforeEach(function () {
    $this->other = User::factory()->operator()->create();
    $this->unknown = (int) User::query()->max('id') + 1000;
});

it('answers an unknown and a forbidden account alike on every route of an account', function (array $permissions) {
    $actor = accountWithCustomRole(...$permissions);

    expect(count(accountRoutes()))->toBeGreaterThanOrEqual(8);
    foreach (accountRoutes() as $route) {
        $label = implode('|', $route->methods()).' '.$route->uri();
        // The first request of a route fills caches.
        askAbout($route, $actor, $this->unknown);
        [$there, $queriesThere] = askAbout($route, $actor, $this->other->id);
        [$gone, $queriesGone] = askAbout($route, $actor, $this->unknown);

        expect($there->status())->toBe(403, $label)
            ->and($gone->status())->toBe(403, $label)
            ->and($gone->json('message'))->toBe($there->json('message'), $label)
            ->and($queriesGone)->toBe($queriesThere, $label);
    }
})->with([
    'who may manage accounts' => [[Permission::UsersManage, Permission::InvitationsCreate]],
    'who may manage accounts and invite nobody' => [[Permission::UsersManage]],
    'who may only invite' => [[Permission::InvitationsCreate]],
    'who may none of it' => [[Permission::CatalogBrowse]],
]);

it('logs the refused attempt the same whether the account exists', function () {
    $actor = accountWithCustomRole(Permission::UsersManage);
    $route = collect(accountRoutes())->first(fn (Route $r) => $r->getName() === 'users.lock');

    foreach ([$this->other->id, $this->unknown] as $id) {
        askAbout($route, $actor, $id)[0]->assertForbidden();
    }

    $entries = AuditEntry::query()->where('action', AuditAction::UserLocked->value)->orderBy('id')->get();
    expect($entries)->toHaveCount(2);
    foreach ($entries as $index => $entry) {
        expect($entry->outcome)->toBe(AuditOutcome::Denied)
            ->and($entry->subject_id)->toBeNull()
            ->and($entry->context['account'])->toBe([$this->other->id, $this->unknown][$index]);
    }
});

it('refuses the factor reset of a forbidden account under its own action on the session API', function () {
    $actor = accountWithCustomRole(Permission::UsersManage, Permission::InvitationsCreate);
    $route = collect(accountRoutes())->first(fn (Route $r) => $r->getName() === 'app-api.users.factors.reset');

    askAbout($route, $actor, $this->other->id)[0]->assertForbidden();

    expect(AuditEntry::query()->where('action', AuditAction::FactorReset->value)->sole()->context['account'])->toBe($this->other->id);
});

it('lets who may act on an account do so without seeing the list', function () {
    $actor = accountWithCustomRole(Permission::UsersManage, Permission::CatalogBrowse);
    $plain = User::factory()->create();
    $plain->syncRoles([]);

    $this->actingAs($actor)->post("/users/{$plain->id}/lock")->assertRedirect();

    expect($plain->fresh()->locked_at)->not->toBeNull();
});

it('keeps the answers of who sees the accounts', function () {
    $actor = accountWithCustomRole(Permission::UsersView, Permission::UsersManage);

    $this->actingAs($actor)->postJson("/users/{$this->other->id}/lock")->assertForbidden()->assertJsonPath('error', 'privilege_escalation');
    $this->actingAs($actor)->postJson("/users/{$this->unknown}/lock")->assertNotFound();
});

it('refuses a route with an account that nobody named', function () {
    RouteFacade::middleware('web')->get('/_unnamed/{user}', fn () => 'open');

    $this->actingAs(accountWithCustomRole(Permission::UsersManage))->getJson("/_unnamed/{$this->other->id}")->assertForbidden();
    app('auth')->forgetGuards();
    $this->actingAs(accountWithCustomRole(Permission::UsersView))->getJson("/_unnamed/{$this->other->id}")->assertOk();
});

it('names the asked account when read, only to who sees the accounts', function () {
    $actor = accountWithCustomRole(Permission::UsersManage);
    $route = collect(accountRoutes())->first(fn (Route $r) => $r->getName() === 'users.lock');
    foreach ([$this->other->id, $this->unknown] as $id) {
        askAbout($route, $actor, $id)[0]->assertForbidden();
    }
    $reader = accountWithCustomRole(Permission::AuditView, Permission::UsersView);
    $blind = accountWithCustomRole(Permission::AuditView);
    $entries = AuditEntry::query()->where('action', AuditAction::UserLocked->value)->orderBy('id')->get();
    // A permission is only granted to the signed-in account, as on the pages.
    $subjects = function (?User $for) use ($entries) {
        if ($for !== null) {
            $this->actingAs($for);
        }

        return array_column(app(AuditPresenter::class)->present($entries, $for), 'subject');
    };

    expect($subjects($reader))->toBe([$this->other->shownName(), "#{$this->unknown}"])
        ->and($subjects($blind))->toBe(["#{$this->other->id}", "#{$this->unknown}"])
        ->and($subjects(null))->toBe(["#{$this->other->id}", "#{$this->unknown}"]);

    // The activity of the account holds the attempt on it, and only that one.
    expect(AuditPresenter::involving($this->other)->pluck('id')->all())->toContain($entries[0]->id)->not->toContain($entries[1]->id)
        ->and(AuditPresenter::involving($this->other->id)->pluck('id')->all())->toContain($entries[0]->id);

    $page = function (User $for, string $url) {
        app('auth')->forgetGuards();

        return $this->actingAs($for)->get($url)->assertOk();
    };
    $filtered = "/audit?who=account:{$this->other->id}";
    $page($reader, "/users/{$this->other->id}")
        ->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.subject', $this->other->shownName()));
    $page($reader, '/dashboard')
        ->assertInertia(fn (AssertableInertia $p) => $p->where('audit.1.subject', $this->other->shownName()));
    $page($this->other, '/account/activity')
        ->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.subject', $this->other->shownName()));
    $page($reader, $filtered)
        ->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.subject', $this->other->shownName()));
    $page($blind, $filtered)
        ->assertInertia(fn (AssertableInertia $p) => $p->where('entries.0.subject', "#{$this->other->id}"));
});

it('does not give an earlier attempt to an account that took the number later', function () {
    $actor = accountWithCustomRole(Permission::UsersManage);
    $reader = accountWithCustomRole(Permission::AuditView, Permission::UsersView);
    $route = collect(accountRoutes())->first(fn (Route $r) => $r->getName() === 'users.lock');
    $next = (int) User::query()->max('id') + 1000;
    askAbout($route, $actor, $next)[0]->assertForbidden();

    $this->travel(1)->minutes();
    $late = User::factory()->create(['id' => $next]);
    $entries = AuditEntry::query()->where('action', AuditAction::UserLocked->value)->get();

    $this->actingAs($reader);

    expect(app(AuditPresenter::class)->present($entries, $reader)[0]['subject'])->toBe("#{$next}")
        ->and(AuditPresenter::involving($late)->pluck('id')->all())->not->toContain($entries[0]->id);
});
