<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as RouteFacade;

/*
 * What a visitor without a sign-in can put into the sessions table stays small, and expired rows go.
 */

beforeEach(function () {
    config(['session.driver' => 'database']);
});

function largestSessionRow(): int
{
    return (int) DB::table('sessions')->selectRaw('coalesce(max(octet_length(payload)), 0) as bytes')->value('bytes');
}

it('keeps the session row small after a refused request to every guest route', function () {
    // Every writing route of the pages that asks for no sign-in.
    $routes = collect(RouteFacade::getRoutes()->getRoutes())->filter(function (Route $route) {
        $stack = array_filter(app('router')->gatherRouteMiddleware($route), 'is_string');

        return array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== []
            && in_array(StartSession::class, $stack, true)
            && array_filter($stack, fn (string $m) => str_starts_with($m, Authenticate::class)) === [];
    });
    expect($routes->count())->toBeGreaterThan(5);

    $large = str_repeat('a', 10_000);
    $input = array_fill_keys(['token', 'email', 'login', 'password', 'username', 'code', 'display_name', '_error_bag'], $large)
        + ['unknown' => $large];
    foreach ($routes as $route) {
        RateLimiter::clear('');
        $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
        $this->flushSession();
        $status = $this->withHeader('Referer', url('/?'.$large))->call(collect($route->methods())->first(), $uri, $input)->getStatusCode();

        expect($status)->toBeLessThan(500, $uri)
            ->and(largestSessionRow())->toBeLessThan(6_000, "{$uri} stored too much");
    }
});

it('bounds what a long address of a page request leaves in the session', function () {
    $this->get('/account?x='.str_repeat('a', 8_000))->assertRedirect();
    $this->get('/login?x='.str_repeat('a', 8_000))->assertOk();

    // Two addresses of at most 8 KiB each, encoded and encrypted.
    expect(largestSessionRow())->toBeGreaterThan(0)->toBeLessThan(40_000);
});

it('removes expired sessions on a schedule', function () {
    $row = fn (string $id, int $age) => ['id' => $id, 'payload' => '', 'last_activity' => now()->subMinutes($age)->getTimestamp()];
    DB::table('sessions')->insert([$row(str_repeat('a', 40), (int) config('session.lifetime') + 5), $row(str_repeat('b', 40), 1)]);

    $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'session-prune-expired');
    expect($event)->not->toBeNull()->and($event->expression)->toBe('*/10 * * * *');
    $event->run(app());

    expect(DB::table('sessions')->pluck('id')->all())->toBe([str_repeat('b', 40)]);
});

it('limits the connections and messages of the live-update server unless the environment says otherwise', function () {
    $app = config('reverb.apps.apps.0');

    expect($app['max_connections'])->toBe(500)
        ->and($app['rate_limiting']['enabled'])->toBeTrue()
        ->and($app['rate_limiting']['max_attempts'])->toBe(120)
        ->and($app['rate_limiting']['terminate_on_limit'])->toBeFalse()
        // Rounds come every 60 s: ping at one, close at the next, so a dead socket goes after about two minutes.
        ->and($app['ping_interval'])->toBeLessThanOrEqual(30);
});
