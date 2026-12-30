<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

/*
| Who may not do something with an account or a role (or anything else behind `can:`) learns nothing about whether
| it exists: the permission is asked first, the row is looked up after it, in the controller. A controller of a
| route behind `can:` therefore never type-hints a model for a route parameter: the framework would look the row
| up before `can:` runs and answer 404 for a missing one and 403 for an existing one.
*/

/** @return list<Route> the routes behind a permission that take a parameter */
function parameterRoutesBehindAPermission(): array
{
    return array_values(array_filter(
        RouteFacade::getRoutes()->getRoutes(),
        fn (Route $route) => $route->parameterNames() !== []
            && collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'can:')),
    ));
}

/** The models a controller action asks the framework to look up for a route parameter. */
function boundModelsOf(Route $route): array
{
    return array_values(array_filter(
        $route->signatureParameters(['subClass' => Model::class]),
        fn (ReflectionParameter $parameter) => in_array($parameter->getName(), $route->parameterNames(), true),
    ));
}

it('type-hints no model for a route parameter behind a permission', function () {
    $bound = [];
    foreach (parameterRoutesBehindAPermission() as $route) {
        foreach (boundModelsOf($route) as $parameter) {
            $bound[] = implode('|', $route->methods()).' '.$route->uri().' ($'.$parameter->getName().')';
        }
    }

    expect(parameterRoutesBehindAPermission())->not->toBeEmpty()
        ->and($bound)->toBe([], 'take the id as int, and look the row up in the action, after `can:`');
});

it('sees a model that is type-hinted (self-test of the reading)', function () {
    RouteFacade::middleware(['web', 'can:users.view'])->get('/_probe/{user}', fn (User $user) => 'x');

    $probe = collect(parameterRoutesBehindAPermission())->first(fn (Route $route) => $route->uri() === '_probe/{user}');

    expect($probe)->not->toBeNull()->and(boundModelsOf($probe))->toHaveCount(1);
});

/** The URI of $route with $value for every parameter. */
function answerUri(Route $route, array $values): string
{
    return '/'.ltrim((string) preg_replace_callback('/\{(\w+)\??\}/', fn (array $m) => (string) ($values[$m[1]] ?? $values['*']), $route->uri()), '/');
}

/** Calls $route as $user, the way its group signs in. */
function callAs(Route $route, User $user, string $uri): TestResponse
{
    $method = collect($route->methods())->first(fn (string $m) => $m !== 'HEAD');
    test()->flushHeaders();
    app('auth')->forgetGuards();

    if (in_array('token-api', $route->gatherMiddleware(), true)) {
        return test()->withToken($user->createToken('probe', ['catalog.browse'])->plainTextToken)->json($method, $uri);
    }

    return test()->actingAs($user, 'web')->withHeader('X-Requested-With', 'tesserarr')->json($method, $uri);
}

it('answers someone without the permission the same for an existing row and a missing one', function () {
    $nobody = User::factory()->create();
    $other = User::factory()->create();
    $existing = ['user' => $other->id, 'role' => Role::findByName('user', 'web')->id, '*' => 1];

    foreach (parameterRoutesBehindAPermission() as $route) {
        $there = callAs($route, $nobody, answerUri($route, $existing));
        $gone = callAs($route, $nobody, answerUri($route, ['*' => 999_999_999]));

        $label = implode('|', $route->methods()).' '.$route->uri();
        expect($gone->status())->toBe($there->status(), $label)
            ->and($gone->json('message'))->toBe($there->json('message'), $label);
    }
});

it('answers a value that is no id with 404 or a refusal, never with a server error', function (string $value) {
    $operator = User::factory()->operator()->create();

    foreach (parameterRoutesBehindAPermission() as $route) {
        $response = callAs($route, $operator, answerUri($route, ['*' => $value]));

        expect($response->status())->toBeLessThan(500, implode('|', $route->methods()).' '.$route->uri().' answered '.$response->status());
    }
})->with(['abc', '99999999999999999999', '0x1', '-1']);
