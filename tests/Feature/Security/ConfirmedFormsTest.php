<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Middleware\RequireConfirmation;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| A refused form does not cost the fresh confirmation
|--------------------------------------------------------------------------
|
| `confirmed:<action>` (mode consume) uses the proof up before the request
| runs, after it has validated the route's FormRequest. A form that the
| controller validates itself is only seen afterwards, when the proof is gone.
|
*/

/** The source of the action's method and of every method of its class that it calls. */
function confirmedActionSource(string $class, string $method, array &$seen = []): string
{
    if (isset($seen[$method]) || ! method_exists($class, $method)) {
        return '';
    }
    $seen[$method] = true;
    $reflection = new ReflectionMethod($class, $method);
    $lines = file((string) $reflection->getFileName());
    $source = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));

    preg_match_all('/(?:\$this->|self::|static::)(\w+)\(/', $source, $calls);
    foreach ($calls[1] as $called) {
        $source .= confirmedActionSource($class, $called, $seen);
    }

    return $source;
}

it('validates the form of every consuming route before the proof is used up', function () {
    $consuming = collect(Route::getRoutes()->getRoutes())->filter(function (RoutingRoute $route) {
        $named = RequireConfirmation::ROUTES[(string) $route->getName()] ?? null;
        if ($named !== null) {
            return $named[1] === 'consume';
        }

        return collect($route->gatherMiddleware())->contains(
            fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'confirmed:') && ! str_contains($middleware, ',')
        );
    });

    $inline = $consuming->filter(function (RoutingRoute $route) {
        $action = $route->getActionName();
        if (! str_contains($action, '@') || str_starts_with($action, 'Laravel\\')) {
            return false;
        }
        [$class, $method] = explode('@', $action);

        return preg_match('/->validate\(|validateWithBag\(|Validator::/', confirmedActionSource($class, $method)) === 1;
    });

    expect($consuming->count())->toBeGreaterThan(20)
        ->and($inline->map(fn (RoutingRoute $route) => $route->getName())->values()->all())->toBe([]);
});
