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
        // The counter name of a limit (`throttle:N,M,<counter>`, ADR-0024) is ours; the limit itself must stay Fortify's.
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

it('lists exactly the routes of Fortify except the two recovery code routes and the password confirmation', function () {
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

    // The confirmation of the whole session is switched off on purpose (issue 288): Fortify's store looks the account
    // up by a column this app's users table does not have, ConfirmationProof replaced it, and its page is gone. The
    // store answers 404 (`password.confirm.store`: same URI and method, not compared otherwise); `password.confirm`
    // (the page) does not exist. These are the routes of Fortify that differ, and no others.
    $off = ['password.confirm.store'];
    $gone = ['two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes', 'password.confirm', 'password.confirmation', 'passkey.confirm', 'passkey.confirm-options'];

    expect(array_keys(array_diff_key($vendor, $mine)))->toEqualCanonicalizing($gone)
        ->and(array_diff_key($mine, array_flip($off)))->toEqual(array_diff_key($vendor, array_flip([...$gone, ...$off])))
        ->and($mine['password.confirm.store']['uri'])->toBe($vendor['password.confirm.store']['uri'])
        ->and($mine['password.confirm.store']['methods'])->toBe($vendor['password.confirm.store']['methods']);
});
