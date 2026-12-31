<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\ConnectionKind;
use App\Http\Middleware\RequireConfirmation;
use App\Http\Throttle\AddressThrottle;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Spatie\Permission\Models\Role;

/*
| What a caller can type into a request never ends in a server error: an id
| that is no id of the database is a route that does not exist (404), and a
| field that arrives as a list where text is meant is refused (4xx).
|
| Every parameter of every route is classified here. A new numeric id goes
| into NUMERIC_PARAMETERS (RoleBoot bounds it), a new text parameter into
| TEXT_PARAMETERS with the reason why its route copes with any text.
*/

const NUMERIC_PARAMETERS = ['grant', 'id', 'identity', 'invitation', 'job', 'passkey', 'pin', 'prefix', 'provider', 'role', 'satellite', 'share', 'token', 'user'];

const TEXT_PARAMETERS = [
    'action' => 'an enum of the confirmable actions',
    'connection' => 'a slug, constrained',
    'hash' => '64 hex characters, constrained',
    'kind' => 'an enum of the connection kinds',
    'path' => 'a file below the public disk, resolved by the framework',
    'provider' => 'the slug of an OIDC provider at its start and callback, constrained',
    'slug' => 'a slug, constrained',
    'step' => 'an enum of the setup steps',
    'way' => 'password, passkey or identity, constrained',
];

/** Routes of development tools and the e2e image, which no production instance has. */
function isDevelopmentRoute(Route $route): bool
{
    return str_starts_with($route->uri(), '_inertia/') || str_starts_with($route->uri(), '_testing/');
}

/** @return list<Route> */
function applicationRoutes(): array
{
    return array_values(array_filter(RouteFacade::getRoutes()->getRoutes(), fn (Route $route) => ! isDevelopmentRoute($route)));
}

/** A slug-constrained `provider` is text, every other one is the id of a row. */
function isNumericParameter(Route $route, string $name): bool
{
    if ($name === 'provider' && str_starts_with($route->uri(), 'auth/oidc/')) {
        return false;
    }

    return in_array($name, NUMERIC_PARAMETERS, true);
}

/** The URI of $route with $values; a parameter without one gets "1". */
function uriWith(Route $route, array $values): string
{
    return '/'.ltrim((string) preg_replace_callback('/\{(\w+)\??\}/', fn (array $m) => (string) ($values[$m[1]] ?? '1'), $route->uri()), '/');
}

function methodOf(Route $route): string
{
    return (string) collect($route->methods())->first(fn (string $m) => $m !== 'HEAD');
}

it('classifies every parameter of every route and bounds every id', function () {
    $unknown = [];
    $unbounded = [];
    foreach (applicationRoutes() as $route) {
        foreach ($route->parameterNames() as $name) {
            if (isNumericParameter($route, $name)) {
                if (($route->wheres[$name] ?? null) !== '[0-9]{1,18}') {
                    $unbounded[] = $route->uri().' {'.$name.'}';
                }
            } elseif (! array_key_exists($name, TEXT_PARAMETERS)) {
                $unknown[] = $route->uri().' {'.$name.'}';
            }
        }
    }

    expect($unknown)->toBe([])->and($unbounded)->toBe([]);
});

it('answers 404 for an id the database cannot hold', function (string $id) {
    $operator = User::factory()->operator()->create();
    $token = $operator->createToken('probe', ['*'])->plainTextToken;

    $checked = 0;
    foreach (applicationRoutes() as $route) {
        $numeric = array_filter($route->parameterNames(), fn (string $name) => isNumericParameter($route, $name));
        if ($numeric === []) {
            continue;
        }
        $values = array_fill_keys($numeric, $id) + ['connection' => 'sonarr', 'slug' => 'plex'];
        app('auth')->forgetGuards();
        $request = in_array('token-api', $route->gatherMiddleware(), true)
            ? $this->withToken($token)
            : $this->actingAs($operator, 'web')->withHeader('X-Requested-With', 'tesserarr');
        $status = $request->json(methodOf($route), uriWith($route, $values))->status();
        expect($status)->toBe(404, methodOf($route).' '.uriWith($route, $values));
        $checked++;
    }

    expect($checked)->toBeGreaterThan(30);
})->with([
    'past the 64 bit range' => '99999999999999999999',
    'past the bound, within 64 bit' => '9223372036854775807',
    'no number' => 'abc',
]);

/** Every field name the application reads from a request, taken from its sources. */
function requestFieldNames(): array
{
    $names = ['login', 'username', 'password', 'password_confirmation', 'email', 'code', 'recovery_code', 'credential', 'name', 'q', 'page', 'lang', 'return', 'step', 'before', 'after', 'token', 'channel_name', 'socket_id', 'remember'];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $source = (string) file_get_contents($file->getPathname());
        // A rule list of a validation ('field' => ['required', ...]) and a direct read of the input.
        preg_match_all("/'([a-z][a-z0-9_]*)(?:\.\*)?(?:\.[a-z0-9_]+)*' => \[\s*'(?:required|nullable|sometimes|present|string|boolean|integer|array|bail)/", $source, $rules);
        preg_match_all("/->(?:input|query|boolean|string|integer|validated)\('([a-z][a-z0-9_]*)'/", $source, $reads);
        preg_match_all("/'([a-z][a-z0-9_]*)' => \\\$this->[A-Za-z]+Rules\(/", $source, $shared);
        $names = [...$names, ...$rules[1], ...$reads[1], ...$shared[1]];
    }

    return array_values(array_diff(array_unique($names), ['_token', '_method']));
}

it('refuses a list where a field is meant to be text, on every route', function (mixed $value) {
    $this->withoutMiddleware([AddressThrottle::class, RequireConfirmation::class]);
    $operator = User::factory()->operator()->create();
    $token = $operator->createToken('probe', ['*'])->plainTextToken;
    $other = User::factory()->withRole('user')->create();
    $connection = connectionOf(ConnectionKind::Sonarr);
    $plex = connectionOf(ConnectionKind::Plex);
    $share = indexedShare(['Movies/Alpha'], 'Movies');
    $provider = oidcProvider();
    $role = Role::create(['name' => 'Input test', 'guard_name' => 'web']);
    $values = [
        'user' => $other->id,
        'role' => $role->id,
        'connection' => $connection->slug,
        'slug' => $plex->slug,
        'share' => $share->id,
        'kind' => 'sonarr',
        'provider' => $provider->id,
    ];
    $fields = array_fill_keys(requestFieldNames(), $value);
    expect(count($fields))->toBeGreaterThan(40);

    $failed = [];
    foreach (applicationRoutes() as $route) {
        $method = methodOf($route);
        $uri = uriWith($route, $route->uri() === 'auth/oidc/{provider}/start' || $route->uri() === 'auth/oidc/{provider}/callback' ? ['provider' => $provider->slug] : $values);
        if (in_array($method, ['GET', 'DELETE'], true)) {
            $uri .= '?'.http_build_query($fields);
        }
        $signedIn = in_array('token-api', $route->gatherMiddleware(), true) ? ['token'] : ['guest', 'operator'];
        foreach ($signedIn as $who) {
            app('auth')->forgetGuards();
            $this->flushHeaders()->flushSession();
            $request = match ($who) {
                'token' => $this->withToken($token),
                'operator' => $this->actingAs($operator->fresh() ?? $operator, 'web')->withHeader('X-Requested-With', 'tesserarr'),
                'guest' => $this->withHeader('X-Requested-With', 'tesserarr'),
            };
            $status = $request->json($method, $uri, in_array($method, ['GET', 'DELETE'], true) ? [] : $fields)->status();
            if ($status >= 500 && $status !== 503) {
                $failed[] = $who.' '.$method.' '.$route->uri().' '.$status;
            }
        }
    }

    expect($failed)->toBe([]);
})->with([
    'a list' => [['x']],
    'a list of lists' => [[['x']]],
    'a map' => [['a' => 'x']],
]);
