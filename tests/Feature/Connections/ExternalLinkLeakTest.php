<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Permission;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Http\Middleware\AddVersionHeader;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;

use function Tests\Support\protectedRoutes;

/*
| The external address of a connection (task 22c) is the address where an operator opens Sonarr, Radarr,
| Prowlarr, Syncthing or Plex. It is a hint to the infrastructure, so it reaches exactly the accounts that may see
| connections, and on exactly the three pages that show a link: the list, the connection page and the status page.
| A marker address is stored in every connection, every protected GET route is called as the accounts that must not
| get it (a friend, an account with the status page alone), in every shape a route answers in, and the marker may
| not turn up anywhere.
*/

const LEAK_EXTERNAL_MARKER = 'external-leak-marker.example.net';

beforeEach(function () {
    Http::fake(['*' => Http::response(['version' => '4.0.11.2680', 'MediaContainer' => ['Directory' => [['key' => '1', 'type' => 'movie', 'title' => 'Movies']], 'version' => '1.41.2.9200']], 200)]);
    foreach (ConnectionKind::cases() as $kind) {
        connectionOf($kind, ['slug' => 'leak-'.$kind->value, 'name' => 'Leak '.$kind->value, 'external_url' => 'https://'.$kind->value.'.'.LEAK_EXTERNAL_MARKER]);
    }
    $this->plex = Connection::query()->where('slug', 'leak-plex')->firstOrFail();
    // A share the friend sees, made from a library: the friend home has a row with a link, so the page is not empty.
    $share = shareFromLibrary($this->plex, '3', 'Leak share');
    grantOn($share, null, 'Movies');
});

/** The URL of $route with its parameters filled by rows that exist. */
function leakUri(Route $route, User $user): string
{
    $uri = preg_replace_callback('/\{(\w+)\??\}/', fn (array $m) => match ($m[1]) {
        'connection' => 'leak-sonarr',
        'kind' => 'sonarr',
        'share' => (string) MediaShare::query()->value('id'),
        default => (string) $user->id,
    }, $route->uri());

    return '/'.ltrim((string) $uri, '/');
}

/**
 * Every GET route as $user, in each shape it answers in, with the body of each answer.
 *
 * @return array<string, string> "route name or uri | shape" => body
 */
function leakBodies(User $user): array
{
    $bodies = [];
    foreach (protectedRoutes() as $route) {
        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }
        $name = $route->getName() ?? $route->uri();
        $uri = leakUri($route, $user);
        $groups = $route->gatherMiddleware();
        auth()->forgetGuards();

        if (in_array('token-api', $groups, true)) {
            // The token path: a token of this account that carries every permission, so the owner's own rights decide.
            $plain = $user->createToken('leak', Permission::values(Permission::cases()))->plainTextToken;
            $bodies[$name.' | token'] = (string) test()->withToken($plain)->getJson($uri)->getContent();

            continue;
        }
        if (in_array('session-api', $groups, true)) {
            $bodies[$name.' | session api'] = (string) test()->actingAs($user, 'web')->getJson($uri, ['X-Requested-With' => 'tesserarr'])->getContent();

            continue;
        }
        $bodies[$name.' | html'] = (string) test()->actingAs($user, 'web')->get($uri)->getContent();
        auth()->forgetGuards();
        // The shape Inertia answers a navigation in, with the props as JSON.
        $bodies[$name.' | inertia'] = (string) test()->actingAs($user, 'web')->get($uri, ['X-Inertia' => 'true', 'X-Inertia-Version' => AddVersionHeader::build()])->getContent();
    }

    return $bodies;
}

/** @param array<string, string> $bodies */
function leakingRoutes(array $bodies): array
{
    return array_keys(array_filter($bodies, fn (string $body) => str_contains($body, LEAK_EXTERNAL_MARKER)));
}

it('never shows an external address to an account without connections.view in html, inertia props or api answers', function (string $who) {
    $user = match ($who) {
        'a friend' => catalogFriend(),
        'status.view alone' => userWithPermissions(['status.view']),
        'status.view and settings.manage' => userWithPermissions(['status.view', 'settings.manage', 'connections.manage']),
    };

    $bodies = leakBodies($user);

    expect($bodies)->not->toBeEmpty()
        // The pages that carry the data were really called: the friend home answered with the share row.
        ->and(count($bodies))->toBeGreaterThan(40)
        ->and(leakingRoutes($bodies))->toBe([]);
})->with(['a friend', 'status.view alone', 'status.view and settings.manage']);

it('shows it to connections.view on exactly the three pages', function () {
    $operator = User::factory()->operator()->create();

    $routes = array_values(array_unique(array_map(fn (string $key) => explode(' | ', $key)[0], leakingRoutes(leakBodies($operator)))));
    sort($routes);

    expect($routes)->toBe(['connections.index', 'connections.show', 'status']);
});

it('gives a friend the library link of a share, which holds no external address', function () {
    $friend = catalogFriend();

    $rows = test()->actingAs($friend)->get('/shared')->assertOk()->inertiaProps('shares');

    expect($rows)->toHaveCount(1)->and($rows[0]['plex_url'])->toStartWith('https://app.plex.tv/desktop/')
        ->and(json_encode($rows))->not->toContain(LEAK_EXTERNAL_MARKER);
});

it('answers a test with the result only, never with an address', function () {
    $operator = User::factory()->operator()->create();

    $answer = (string) test()->actingAs($operator)->postJson('/api/v1/app/connections/leak-sonarr/test', [], ['X-Requested-With' => 'tesserarr'])->assertOk()->getContent();

    expect($answer)->not->toContain(LEAK_EXTERNAL_MARKER);
});
