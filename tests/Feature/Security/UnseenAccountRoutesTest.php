<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;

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
