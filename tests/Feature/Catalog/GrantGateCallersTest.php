<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Catalog\Attributes\CatalogAccess;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Spies\GrantGateSpy;

use function Tests\Support\catalogRoutes;
use function Tests\Support\routesTouching;

/*
| Everything that shows or changes what a media share holds goes through the
| one GrantGate (task 21). A read enters it exactly once per request, a rule
| change not at all (the permission on the route is its guard). A route that
| reaches the catalogue classes without saying so fails here with its URI.
*/

/** The routes that carry #[CatalogAccess], by name, with whether they read folders. */
const EXPECTED_CATALOG_ROUTES = [
    'api.catalog.level' => true,
    'api.catalog.share_summary' => true,
    'api.catalog.shares' => true,
    'app-api.catalog.level' => true,
    'app-api.catalog.plex' => true,
    'app-api.catalog.search' => true,
    'app-api.grants.destroy' => false,
    'app-api.grants.reactivate' => false,
    'app-api.shares.grants.bulk' => false,
    'app-api.shares.grants.index' => false,
    'app-api.shares.rescan' => false,
    'app-api.shares.search' => true,
    'catalog.index' => true,
    'friend.home' => true,
    'media-shares.grants' => false,
];

function routeNamed(string $name): Route
{
    return collect(Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->first(fn (Route $r) => $r->getName() === $name) ?? throw new RuntimeException("no route {$name}");
}

it('lists exactly the routes that carry #[CatalogAccess]', function () {
    $found = [];
    foreach (catalogRoutes() as $route) {
        [$class, $method] = Tests\Support\controllerOf($route);
        $found[(string) $route->getName()] = (new ReflectionMethod($class, $method))->getAttributes(CatalogAccess::class)[0]->newInstance()->reads;
    }
    ksort($found);

    expect($found)->toBe(EXPECTED_CATALOG_ROUTES);
});

it('fails for a route that reaches the catalogue classes without #[CatalogAccess]', function () {
    $withAttribute = array_map(fn (Route $r) => $r->uri(), catalogRoutes());
    $without = array_values(array_filter(
        routesTouching(Tests\Support\CATALOG_CLASSES),
        fn (Route $r) => ! in_array($r->uri(), $withAttribute, true),
    ));

    expect(array_map(fn (Route $r) => $r->uri(), $without))->toBe([]);
});

/** The routes that make figures per share (task 21a): the list of shares once, then the folders of each share once. */
const ENTRIES_PER_SHARE = ['api.catalog.share_summary', 'friend.home', 'app-api.catalog.search'];

it('enters the gate exactly once per request on every route that reads folders', function () {
    $friend = catalogFriend();
    $manager = userWithPermissions(['catalog.browse', 'grants.manage']);
    $share = indexedShare(['Serien/Alpha', 'Serien/Beta', 'Filme/Gamma']);
    foreach ([$friend, $manager] as $who) {
        grantOn($share, $who, 'Serien');
    }
    $spy = GrantGateSpy::install();

    $calls = [
        'catalog.index' => fn () => test()->actingAs($friend)->get('/catalog'),
        'app-api.catalog.level' => fn () => getLevel($friend, $share, ['path' => 'Serien']),
        'app-api.catalog.plex' => fn () => test()->actingAs($friend)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/plex-libraries'),
        'app-api.catalog.search' => fn () => test()->actingAs($friend)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/search?q=alp'),
        'app-api.shares.search' => fn () => test()->actingAs($manager)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/shares/'.$share->id.'/folders/search?q=alp'),
        'friend.home' => fn () => test()->actingAs($friend)->get('/shared'),
        'api.catalog.share_summary' => fn () => test()->withToken($friend->createToken('t3', ['catalog.browse'])->plainTextToken)->getJson('/api/v1/catalog/share-summary'),
        'api.catalog.shares' => fn () => test()->withToken($friend->createToken('t', ['catalog.browse'])->plainTextToken)->getJson('/api/v1/catalog/shares'),
        'api.catalog.level' => fn () => test()->withToken($friend->createToken('t2', ['catalog.browse'])->plainTextToken)->getJson('/api/v1/catalog/shares/'.$share->id.'/level?path=Serien'),
    ];
    expect(array_keys($calls))->toEqualCanonicalizing(array_keys(array_filter(EXPECTED_CATALOG_ROUTES)));

    foreach ($calls as $name => $call) {
        auth()->forgetGuards();
        $call();
        // The friend sees one share: the list of shares is one entry, the folders of that share the second.
        $expected = in_array($name, ENTRIES_PER_SHARE, true) ? 2 : 1;
        expect($spy->entriesFor(routeNamed($name)))->toBe($expected, $name.' entered the gate '.$spy->entriesFor(routeNamed($name)).' times');
    }
});

it('does not enter the gate on a route that changes the rules or the index', function () {
    Queue::fake();
    $operator = User::factory()->operator()->create();
    $share = indexedShare(['Serien/Alpha']);
    $rule = grantOn($share, null, 'Serien');
    $spy = GrantGateSpy::install();
    $as = fn () => test()->actingAs($operator)->withHeader('X-Requested-With', 'tesserarr');

    $as()->getJson('/api/v1/app/shares/'.$share->id.'/grants')->assertOk();
    $as()->postJson('/api/v1/app/shares/'.$share->id.'/grants/bulk', ['paths' => ['Serien/Alpha'], 'action' => 'grant', 'audience' => 'all'])->assertOk();
    $as()->postJson('/api/v1/app/shares/'.$share->id.'/rescan', ['path' => ''])->assertStatus(202);
    $as()->deleteJson('/api/v1/app/grants/'.$rule->id)->assertOk();
    test()->actingAs($operator)->get('/media-shares/'.$share->id.'/grants')->assertOk();

    expect($spy->entries())->toBe(0);
});
