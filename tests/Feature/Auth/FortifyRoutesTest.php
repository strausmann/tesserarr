<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;

/*
| routes/fortify.php lists Fortify's routes ourselves (task 12): Fortify's
| own file minus the two recovery code routes. This test loads the vendor file
| into a fresh router and compares name, path, methods and middleware, so a
| Fortify update that adds, moves or hardens a route fails here instead of
| being missed silently (review round 1, M4).
*/

/** @return array<string, array{uri: string, methods: list<string>, middleware: list<string>}> */
function routeShape(iterable $routes): array
{
    $shape = [];
    foreach ($routes as $route) {
        /** @var Route $route */
        // The counter name of a limit (`throttle:6,1,password-guess`, ADR-0024) is ours; the limit itself must stay Fortify's.
        $middleware = array_values(array_map(
            fn (string $m) => preg_replace('/^(throttle:\d+,\d+),[^,]+$/', '$1', $m),
            array_filter((array) $route->middleware(), fn ($m) => is_string($m)),
        ));
        sort($middleware);
        $shape[(string) $route->getName()] = ['uri' => $route->uri(), 'methods' => $route->methods(), 'middleware' => $middleware];
    }
    ksort($shape);

    return $shape;
}

it('lists exactly the routes of Fortify except the two recovery code routes', function () {
    $ours = RouteFacade::getRoutes();
    $fresh = new Router(app('events'), app());
    RouteFacade::swap($fresh);
    try {
        require base_path('vendor/laravel/fortify/routes/routes.php');
    } finally {
        RouteFacade::swap(app('router'));
    }
    $vendor = routeShape($fresh->getRoutes()->getRoutes());
    $mine = routeShape(array_filter($ours->getRoutes(), fn (Route $r) => array_key_exists((string) $r->getName(), $vendor)));

    // `password.confirm.store` is switched off on purpose (404, issue 288): Fortify's store looks the account up by a
    // column this app's users table does not have. It is the one route of Fortify that differs, and no other.
    $off = ['password.confirm.store'];

    expect(array_keys(array_diff_key($vendor, $mine)))->toEqualCanonicalizing(['two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes'])
        ->and(array_diff_key($mine, array_flip($off)))->toEqual(array_diff_key($vendor, array_flip(['two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes', ...$off])))
        ->and($mine['password.confirm.store']['uri'])->toBe($vendor['password.confirm.store']['uri'])
        ->and($mine['password.confirm.store']['methods'])->toBe($vendor['password.confirm.store']['methods']);
});
