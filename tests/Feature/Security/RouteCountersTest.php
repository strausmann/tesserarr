<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Throttle\RouteCounters;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

// Issue 288: `throttle:N,M` alone keys a signed-in person by the account only, so every route limited that way
// shared one counter. Every limited route now names its counter (its own route name, or the name of a group of
// routes that share a budget on purpose, RouteCounters::SHARED).

it('gives every limited route a counter of its own: none uses the counter of the person that all of them shared', function () {
    $bare = collect(RouteCounters::limited(app(Router::class)))
        ->filter(fn (array $one) => ! $one['named'] && $one['counter'] === null)
        ->map(fn (array $one) => $one['route'].' ('.$one['entry'].')')
        ->all();

    expect($bare)->toBe([], 'name a counter as the third parameter: throttle:N,M,<route name or shared group>');
});

it('lists the routes that were limited at the time of the rule, so the list cannot silently get shorter', function () {
    $limited = collect(RouteCounters::limited(app(Router::class)))->pluck('route')->unique()->all();

    // Only a few of the routes, from every file and of every kind (numeric, named limiter, group). The name of a
    // route may carry the prefix of its file (`app-api.`), so the end of the name counts.
    foreach (['satellites.store', 'tokens.store', 'connections.plex.poll', 'password.confirm.store',
        'invite.check', 'settings.mail.test', 'login.store', 'passkey.login'] as $name) {
        expect(collect($limited)->contains(fn (string $route) => $route === $name || str_ends_with($route, '.'.$name)))
            ->toBeTrue("the limited route {$name} is not found");
    }
});

it('keeps a counter of its own per route, apart from the groups that share one on purpose', function () {
    $numeric = collect(RouteCounters::limited(app(Router::class)))->where('named', false);

    foreach ($numeric->groupBy('counter') as $counter => $entries) {
        $routes = $entries->pluck('route')->unique()->all();
        if (array_key_exists((string) $counter, RouteCounters::SHARED)) {
            expect(count($routes))->toBeGreaterThan(1, "the shared counter \"{$counter}\" has one route only: drop it from RouteCounters::SHARED");

            continue;
        }
        // The counter is the name of the route as written in the file (the file's prefix, `app-api.`, is not part of it).
        expect(count($routes))->toBe(1, "the counter \"{$counter}\" is used by several routes: name the group in RouteCounters::SHARED, or give each route its own counter");
        expect($routes[0] === $counter || str_ends_with($routes[0], '.'.$counter))
            ->toBeTrue("the route {$routes[0]} uses the counter \"{$counter}\", not its own name");
    }
});

it('names each shared counter with a reason and no group is empty', function () {
    $used = collect(RouteCounters::limited(app(Router::class)))->where('named', false)->pluck('counter')->unique()->all();

    foreach (RouteCounters::SHARED as $name => $reason) {
        expect($reason)->not->toBe('');
        expect($used)->toContain($name);
    }
});

it('registers every named limiter that a route asks for', function () {
    $missing = collect(RouteCounters::limited(app(Router::class)))
        ->where('named', true)
        ->filter(fn (array $one) => app(RateLimiter::class)->limiter($one['counter']) === null)
        ->pluck('route')
        ->all();

    expect($missing)->toBe([]);
});

it('does not let a shared counter hold routes with different budgets for the same thing: the strictest limit counts for the group', function () {
    // A group shares one count; each route compares it with its own maximum. The limits of a group are the
    // numbers the routes had before (all at most 20 for a token, 10 for a proof or a redemption, 6 for a password).
    $maxima = collect(RouteCounters::limited(app(Router::class)))
        ->where('named', false)
        ->whereIn('counter', array_keys(RouteCounters::SHARED))
        ->groupBy('counter')
        ->map(fn ($entries) => $entries->pluck('maxAttempts')->unique()->values()->all())
        ->all();

    expect($maxima)->toEqualCanonicalizing([
        'issue-token' => [20],
        'password-guess' => [6],
        'invite-redeem' => [10],
        'confirmation-proof' => [10],
        'mfa-passkey' => [10],
        'mail-connect' => [10],
        'connection-test' => [30],
    ]);
});

it('leaves the other limits alone when one is used up', function () {
    Route::middleware(['web', 'auth'])->get('/_probe/a', fn () => 'ok')->middleware('throttle:2,1,probe-a');
    Route::middleware(['web', 'auth'])->get('/_probe/b', fn () => 'ok')->middleware('throttle:2,1,probe-b');
    $this->actingAs(User::factory()->create());

    $this->get('/_probe/a')->assertOk();
    $this->get('/_probe/a')->assertOk();
    $this->get('/_probe/a')->assertStatus(429);

    $this->get('/_probe/b')->assertOk();
    $this->get('/_probe/b')->assertOk();
});

it('shows the counter-test: without a counter name the same two routes use up each other', function () {
    Route::middleware(['web', 'auth'])->get('/_probe/c', fn () => 'ok')->middleware('throttle:2,1');
    Route::middleware(['web', 'auth'])->get('/_probe/d', fn () => 'ok')->middleware('throttle:2,1');
    $this->actingAs(User::factory()->create());

    $this->get('/_probe/c')->assertOk();
    $this->get('/_probe/c')->assertOk();

    // The failing behaviour of before: d answers 429 though nothing was asked of it.
    $this->get('/_probe/d')->assertStatus(429);
});

it('keeps a shared counter shared: the routes of a group use up one budget', function () {
    Route::middleware(['web', 'auth'])->get('/_probe/e', fn () => 'ok')->middleware('throttle:2,1,probe-group');
    Route::middleware(['web', 'auth'])->get('/_probe/f', fn () => 'ok')->middleware('throttle:2,1,probe-group');
    $this->actingAs(User::factory()->create());

    $this->get('/_probe/e')->assertOk();
    $this->get('/_probe/f')->assertOk();
    $this->get('/_probe/e')->assertStatus(429);
    $this->get('/_probe/f')->assertStatus(429);
});

it('keeps no address and no name in a key in plain text', function () {
    Route::middleware(['web', 'auth'])->get('/_probe/g', fn () => 'ok')->middleware('throttle:5,1,probe-g');
    Route::middleware('web')->get('/_probe/h', fn () => 'ok')->middleware('throttle:5,1,probe-h');
    $person = User::factory()->create(['username' => 'plain-name-of-a-person']);

    $this->actingAs($person)->get('/_probe/g')->assertOk();
    auth()->logout();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->get('/_probe/h')->assertOk();

    $store = Cache::store()->getStore();
    $keys = array_keys((fn () => $this->storage)->call($store));

    expect($keys)->not->toBeEmpty();
    foreach ($keys as $key) {
        expect($key)->not->toContain('plain-name-of-a-person')->not->toContain('203.0.113.77');
    }
});
