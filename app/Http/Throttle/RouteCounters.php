<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Throttle;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Routing\Router;

/**
 * The counters behind `throttle:N,M,<counter>` (issue 288).
 *
 * `throttle:N,M` alone keys a signed-in person by the account only, so every such route shares one counter and
 * polling one route can use up the limit of another. Every route therefore names its counter as the third
 * parameter: its own route name, or the name of a group where the routes are meant to share a budget. The keys
 * stay what the framework makes of them (the counter name and a SHA-1 of the person's id, or of the address for a
 * guest): no address, name or other detail of a person stands in a key in plain text.
 *
 * Shared counters are named in {@see self::SHARED}: sensitive routes (a proof, a token, a redemption, a mail
 * connection) keep a budget that cannot be stretched by spreading the requests over several routes.
 */
final class RouteCounters
{
    /**
     * The counters several routes share on purpose, with the reason. A new route joins one only by an entry here
     * (the guard test fails otherwise).
     *
     * @var array<string, string>
     */
    public const SHARED = [
        'issue-token' => 'issuing a token (a token page or a satellite registration): one budget however it is asked for',
        'invite-redeem' => 'redeeming an invitation: the check and the three steps of the first sign-in method',
        'confirmation-proof' => 'the fresh proof for a sensitive action (passkey options, passkey, upstream sign-in)',
        'mfa-passkey' => 'the second factor of the sign-in by passkey (options and answer)',
        'mail-connect' => 'connecting the mail account (discovery, device code, code, secret)',
        'connection-test' => 'tests of a connection to an outside service (draft and saved)',
    ];

    /**
     * Every throttle entry that really runs for every route: the middleware as the router resolves it (groups
     * unfolded, aliases and classes alike, `withoutMiddleware` applied), not as the route file wrote it. Each entry
     * is the route (name, or the URI of one without a name), the entry as resolved, and what it names: `counter`
     * is the counter name of a numeric entry (`throttle:N,M,<counter>`), or the limiter of a named one
     * (`throttle:login`, `named` true), or null for the form without any name, which shares the one counter of the
     * person (`throttle:N,M`, `throttle:N` or no parameter at all: `maxAttempts` is null for the latter).
     *
     * @return list<array{route: string, uri: string, entry: string, named: bool, counter: ?string, maxAttempts: ?int}>
     */
    public static function limited(Router $router): array
    {
        $found = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            foreach ($router->gatherRouteMiddleware($route) as $middleware) {
                $entry = self::asThrottle($middleware);
                if ($entry === null) {
                    continue;
                }
                $parameters = $entry === '' ? [] : explode(',', $entry);
                $named = $parameters !== [] && ! is_numeric($parameters[0]);
                $found[] = [
                    'route' => $route->getName() ?? $route->uri(),
                    'uri' => $route->uri(),
                    'entry' => $middleware,
                    'named' => $named,
                    'counter' => $named ? $parameters[0] : ($parameters[2] ?? null),
                    'maxAttempts' => $named || $parameters === [] ? null : (int) $parameters[0],
                ];
            }
        }

        return $found;
    }

    /** The parameters of a throttle middleware (after the colon, '' without any), or null for any other middleware. */
    private static function asThrottle(mixed $middleware): ?string
    {
        if (! is_string($middleware)) {
            return null;
        }
        foreach ([ThrottleRequests::class, ThrottleRequestsWithRedis::class, 'throttle'] as $class) {
            if ($middleware === $class) {
                return '';
            }
            if (str_starts_with($middleware, $class.':')) {
                return substr($middleware, strlen($class) + 1);
            }
        }

        return null;
    }

    /**
     * The names the numeric entries put in front of the key (the counters of one person).
     *
     * @return list<string>
     */
    public static function counterNames(Router $router): array
    {
        $names = [];
        foreach (self::limited($router) as $one) {
            if (! $one['named'] && $one['counter'] !== null) {
                $names[$one['counter']] = true;
            }
        }

        return array_keys($names);
    }

    /** Empties the counters of one person: the e2e sign-in starts every spec with none used up. */
    public static function clearFor(RateLimiter $limiter, Router $router, Authenticatable $person): void
    {
        $signature = sha1((string) $person->getAuthIdentifier()); // nosemgrep: php.lang.security.weak-crypto.weak-crypto (the key of the framework, not a secret)
        foreach (self::counterNames($router) as $name) {
            $limiter->clear($name.$signature);
        }
        // The counters of before this rule, and of a route with no counter name.
        $limiter->clear($signature);
    }
}
