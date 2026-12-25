<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\User;
use Illuminate\Testing\TestResponse;

/*
| The search behind the magnifier of the catalogue on a phone: folder names over every share the account sees, cut by
| the grant gate. An account finds what it would find by browsing and never the name of a folder it may not see.
*/

/** Asks the search as $user with a session. */
function findFolders(User $user, string $q): TestResponse
{
    auth()->forgetGuards();

    return test()->actingAs($user)->withHeader('X-Requested-With', 'tesserarr')
        ->getJson('/api/v1/app/catalog/search?'.http_build_query(['q' => $q]));
}

/** @return list<string> */
function foundPaths(TestResponse $response): array
{
    return array_map(fn (array $hit) => $hit['path'], $response->json('hits'));
}

it('finds only the folders a friend may see, and no name from a folder he may not', function () {
    $share = indexedShare(['Serien/Lichtblick', 'Serien2/Lichtgeheim', 'Filme/Lichtspiel']);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');

    $found = findFolders($friend, 'licht')->assertOk();

    expect(foundPaths($found))->toBe(['Serien/Lichtblick'])
        ->and($found->getContent())->not->toContain('Geheim')->not->toContain('Lichtspiel');
});

it('does not find the folder of a rule that is only on the way: the name shows, the size does not', function () {
    $share = indexedShare(['Alben/Sommerlicht', 'Alben/Winterlicht']);
    setFolderValues($share, ['Alben' => [9_000_000, 1_700_000_100]]);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Alben/Sommerlicht');

    $named = findFolders($friend, 'alben')->assertOk();
    $both = findFolders($friend, 'sommerlicht')->assertOk();

    expect(foundPaths($named))->toBe(['Alben'])
        ->and($named->json('hits.0.size_bytes'))->toBeNull()
        ->and(foundPaths($both))->toBe(['Alben/Sommerlicht'])
        ->and($both->json('hits.0.size_bytes'))->toBeInt();
    expect(foundPaths(findFolders($friend, 'winterlicht')))->toBe([]);
});

it('searches every share the account sees and names the share of each hit', function () {
    $first = indexedShare(['Serien/Lichtblick'], 'Serien-NAS');
    $second = indexedShare(['Filme/Lichtspiel'], 'Filme-NAS');
    $friend = catalogFriend();
    grantOn($first, $friend, 'Serien');
    grantOn($second, $friend, 'Filme');

    $hits = findFolders($friend, 'licht')->assertOk()->json('hits');

    expect(array_map(fn (array $h) => [$h['share_name'], $h['share_id'], $h['path']], $hits))->toBe([
        ['Filme-NAS', $second->id, 'Filme/Lichtspiel'],
        ['Serien-NAS', $first->id, 'Serien/Lichtblick'],
    ]);
});

it('finds everything for an account that sees all, and nothing for one without a rule', function () {
    indexedShare(['Serien/Lichtblick']);

    expect(foundPaths(findFolders(userWithPermissions(['catalog.browse', 'catalog.view_all']), 'licht')))->toBe(['Serien/Lichtblick'])
        ->and(foundPaths(findFolders(catalogFriend(), 'licht')))->toBe([]);
});

it('finds nothing for a locked account', function () {
    $share = indexedShare(['Serien/Lichtblick']);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');
    $friend->forceFill(['locked_at' => now()])->save();

    $response = findFolders($friend, 'licht');

    expect($response->status())->toBeIn([401, 403])->and($response->getContent())->not->toContain('Lichtblick');
});

it('refuses an account without the right to browse', function () {
    indexedShare(['Serien/Lichtblick']);

    findFolders(userWithPermissions(['audit.view']), 'licht')->assertForbidden();
});

it('takes a fragment of three characters at least, and tells the page how many', function (string $q) {
    indexedShare(['Serien/Lichtblick']);
    $friend = catalogFriend();

    findFolders($friend, $q)->assertStatus(422)->assertJson(['error' => 'fragment_too_short', 'min' => 3]);
})->with(['li', '  li ', 'ab']);

it('takes the wildcards of a pattern as the characters they are', function () {
    $share = indexedShare(['Serien/50%_Rabatt', 'Serien/Lichtblick']);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');

    expect(foundPaths(findFolders($friend, '%_R')))->toBe(['Serien/50%_Rabatt'])
        ->and(foundPaths(findFolders($friend, '%%%')))->toBe([]);
});

it('answers at most 50 hits over all shares', function () {
    $names = array_map(fn (int $i) => 'Serien/Licht'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), range(1, 60));
    $share = indexedShare($names);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');

    expect(findFolders($friend, 'licht')->assertOk()->json('hits'))->toHaveCount(50);
});

it('says that hits were cut off, and only when more than 50 folders match', function (int $folders, bool $truncated) {
    $share = indexedShare(array_map(fn (int $i) => 'Serien/Licht'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), range(1, $folders)));
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');

    findFolders($friend, 'licht')->assertOk()->assertJson(['truncated' => $truncated]);
})->with([[50, false], [51, true]]);

it('says that hits were cut off when a later share no longer fits', function () {
    $first = indexedShare(array_map(fn (int $i) => 'Serien/Licht'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), range(1, 50)), 'A-NAS');
    $second = indexedShare(['Filme/Lichtspiel'], 'B-NAS');
    $friend = catalogFriend();
    grantOn($first, $friend, 'Serien');
    grantOn($second, $friend, 'Filme');

    findFolders($friend, 'licht')->assertOk()->assertJson(['truncated' => true]);
});

it('refuses a request without a query or with one that is far too long', function () {
    $friend = catalogFriend();

    test()->actingAs($friend)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/search')->assertStatus(422);
    findFolders($friend, str_repeat('a', 101))->assertStatus(422);
});

it('needs the header of the session API', function () {
    test()->actingAs(catalogFriend())->getJson('/api/v1/app/catalog/search?q=licht')->assertStatus(403);
});

it('limits the search by a counter of its own', function () {
    indexedShare(['Serien/Lichtblick']);
    $friend = catalogFriend();

    for ($i = 0; $i < 60; $i++) {
        findFolders($friend, 'licht')->assertOk();
    }

    findFolders($friend, 'licht')->assertStatus(429);
});
