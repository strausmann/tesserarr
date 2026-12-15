<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\ConnectionKind;
use App\Connections\Plex\PlexWebLink;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
| The link "Open in Plex" of a friend (task 22c, Friend-Share-OpenInPlex): a share that was made from a Plex library
| opens that whole library at app.plex.tv. The link is built from the identifier of the server and the key of the
| library, never from an address of the server, and it is on the rows the grant gate shows the account and nowhere
| else. A share made by hand has no link and no empty place; what a friend sees in Plex is Plex's decision.
*/

beforeEach(function () {
    $this->friend = catalogFriend();
    $this->plex = connectionOf(ConnectionKind::Plex, [
        'slug' => 'plex-a', 'name' => 'Plex A',
        'base_url' => 'https://plex-internal-marker.example.invalid:32400',
        'external_url' => 'https://plex-external-marker.example.net',
        'machine_identifier' => plexMachineId(1),
    ]);
});

/** The `plex_url` of the row of $share in what the friend home shows $user. */
function homePlexUrl(User $user, int $shareId): mixed
{
    auth()->forgetGuards();
    $rows = test()->actingAs($user)->get('/shared')->assertOk()->inertiaProps('shares');
    $row = collect($rows)->firstWhere('id', $shareId);

    return $row === null ? 'no such row' : $row['plex_url'];
}

it('builds the plex library link from the machine identifier and section key and never from the server address', function () {
    $share = shareFromLibrary($this->plex, '3');
    grantOn($share, null, 'Movies');

    $url = homePlexUrl($this->friend, $share->id);

    expect($url)->toBe(PlexWebLink::library(plexMachineId(1), '3'))
        ->toBe('https://app.plex.tv/desktop/#!/media/'.plexMachineId(1).'/com.plexapp.plugins.library?source=3');
    // Neither address of the connection is in anything the friend gets.
    $page = json_encode(test()->actingAs($this->friend)->get('/shared')->inertiaProps());
    expect($page)->not->toContain('plex-internal-marker')->not->toContain('plex-external-marker');
});

it('shows the open in plex link for a share created from a library and to a friend who sees the share', function () {
    $share = shareFromLibrary($this->plex, '3');
    grantOn($share, $this->friend, 'Movies');

    expect(homePlexUrl($this->friend, $share->id))->toBe(PlexWebLink::library(plexMachineId(1), '3'));
});

it('shows no link when the machine identifier is unknown and labels the open button "open plex"', function () {
    DB::table('connections')->where('id', $this->plex->id)->update(['machine_identifier' => null]);
    $share = shareFromLibrary($this->plex->fresh(), '3');
    grantOn($share, null, 'Movies');

    // No link into the library (there is no identifier to build it from): the opening page of Plex Web, and the
    // page words the button "Open Plex" for exactly this address (resources/js/pages/Shares.test.ts).
    expect(homePlexUrl($this->friend, $share->id))->toBe(PlexWebLink::home())->toBe('https://app.plex.tv/desktop/');
});

it('shows no link on a manually created share', function () {
    $manual = indexedShare(['Movies/Alpha'], 'By hand');
    grantOn($manual, null, 'Movies');
    $orphan = shareFromLibrary(null, '3', 'Connection gone');
    grantOn($orphan, null, 'Movies');

    expect(homePlexUrl($this->friend, $manual->id))->toBeNull()
        // The connection of a share was deleted: the share stays, the link goes.
        ->and(homePlexUrl($this->friend, $orphan->id))->toBeNull();
});

it('adds plex_url only to shares the owner sees and that were imported', function () {
    $imported = shareFromLibrary($this->plex, '3', 'Imported');
    $manual = indexedShare(['Movies/Beta'], 'Manual');
    $hidden = shareFromLibrary($this->plex, '4', 'Hidden');
    grantOn($imported, $this->friend, 'Movies');
    grantOn($manual, $this->friend, 'Movies');
    grantOn($hidden, catalogFriend(), 'Movies');

    $token = $this->friend->createToken('t', ['catalog.browse'])->plainTextToken;
    auth()->forgetGuards();
    $answer = test()->withToken($token)->getJson('/api/v1/catalog/share-summary')->assertOk()->json();
    $urls = collect($answer['shares'])->pluck('plex_url', 'name')->all();

    // The share of somebody else's rule is not in the answer at all, and so is its link.
    expect($urls)->toBe(['Imported' => PlexWebLink::library(plexMachineId(1), '3'), 'Manual' => null])
        ->and(json_encode($answer))->not->toContain(plexMachineId(1).'/com.plexapp.plugins.library?source=4');
});

it('shows no link to a friend without the grant, on the share list, the catalogue and every prop', function () {
    $share = shareFromLibrary($this->plex, '3');
    grantOn($share, catalogFriend(), 'Movies');
    Http::fake();

    auth()->forgetGuards();
    $this->actingAs($this->friend);
    $pages = [
        test()->get('/shared')->assertOk()->inertiaProps(),
        test()->get('/catalog')->assertOk()->inertiaProps(),
    ];

    foreach ($pages as $props) {
        expect(json_encode($props))->not->toContain(plexMachineId(1))->not->toContain('https://app.plex.tv')->not->toContain('https:\/\/app.plex.tv');
    }
    // The shares of the catalogue carry no link, whoever looks.
    $operator = User::factory()->operator()->create();
    auth()->forgetGuards();
    expect(json_encode(test()->actingAs($operator)->get('/catalog')->inertiaProps('shares')))->not->toContain('plex_url');
});

it('gives each plex library of the catalogue its link for catalog.view_all only', function () {
    Http::fake(['*' => Http::response(['MediaContainer' => ['Directory' => [['key' => '1', 'type' => 'movie', 'title' => 'Movies'], ['key' => '2', 'type' => 'show', 'title' => 'Shows']]]], 200)]);
    $viewer = userWithPermissions(['catalog.browse', 'catalog.view_all']);
    $other = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-b', 'name' => 'Plex B', 'base_url' => 'https://plex-b.example.invalid:32400']);

    $answer = $this->actingAs($viewer)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/plex-libraries')->assertOk();

    expect($answer->json('servers.0.libraries.0.web_url'))->toBe(PlexWebLink::library(plexMachineId(1), '1'))
        ->and($answer->json('servers.0.libraries.1.web_url'))->toBe(PlexWebLink::library(plexMachineId(1), '2'))
        // A server whose identifier no test has read yet has libraries without a link.
        ->and($answer->json('servers.1.connection.slug'))->toBe($other->slug)
        ->and($answer->json('servers.1.libraries.0.web_url'))->toBeNull()
        ->and($answer->getContent())->not->toContain('plex-internal-marker')->not->toContain('plex-external-marker');

    // Without catalog.view_all there is no list, so there is no link.
    auth()->forgetGuards();
    $this->actingAs($this->friend)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/plex-libraries')->assertForbidden();
});

it('builds the friend share list without one query per share', function () {
    $queries = function (int $shares): int {
        DB::table('share_visits')->delete();
        $friend = catalogFriend();
        for ($i = 0; $i < $shares; $i++) {
            $share = shareFromLibrary($this->plex, (string) ($i + 10), 'Library '.$shares.'-'.$i);
            grantOn($share, $friend, 'Movies');
        }
        auth()->forgetGuards();
        $this->actingAs($friend);
        DB::enableQueryLog();
        $rows = test()->get('/shared')->assertOk()->inertiaProps('shares');
        $connectionQueries = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'from "connections"'))->count();
        DB::flushQueryLog();
        DB::disableQueryLog();
        expect(collect($rows)->whereNotNull('plex_url'))->toHaveCount($shares);

        return $connectionQueries;
    };

    // One query for the connections of all the shares, however many there are.
    expect($queries(1))->toBe(1)->and($queries(4))->toBe(1);
});
