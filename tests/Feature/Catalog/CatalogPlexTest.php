<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\ConnectionKind;
use Illuminate\Support\Facades\Http;

/*
| What the catalogue page knows of Plex before it asks for the libraries: which
| Plex connections exist (from the database, no request to a server) and
| whether this account may read their libraries. The empty state of the page is
| derived from this, never from an assumption. The libraries themselves come
| from the session API (CatalogTreeTest, PlexReaderTest).
*/

it('tells the page which Plex servers exist and and that it may open their pages', function () {
    connectionOf(ConnectionKind::Plex, ['slug' => 'plex-home', 'name' => 'Plex Home']);
    connectionOf(ConnectionKind::Sonarr);
    $viewer = userWithPermissions(['catalog.browse', 'catalog.view_all', 'connections.view']);

    $plex = $this->actingAs($viewer)->get('/catalog')->inertiaProps('plex');

    expect($plex)->toBe([
        'can_open' => true,
        'servers' => [['slug' => 'plex-home', 'name' => 'Plex Home']],
    ]);
});

it('keeps the names of the Plex servers from an account that may neither read nor see connections', function () {
    connectionOf(ConnectionKind::Plex, ['name' => 'Plex Home']);
    $friend = catalogFriend();

    expect($this->actingAs($friend)->get('/catalog')->inertiaProps('plex'))->toBe(['can_open' => false, 'servers' => []]);
});

it('lists the servers for an account that sees connections but cannot read the libraries', function () {
    connectionOf(ConnectionKind::Plex, ['slug' => 'plex-home', 'name' => 'Plex Home']);
    $keeper = userWithPermissions(['catalog.browse', 'grants.manage', 'connections.view']);

    $page = $this->actingAs($keeper)->get('/catalog');
    $plex = $page->inertiaProps('plex');

    expect($page->inertiaProps('sees_all'))->toBeFalse()
        ->and($plex['servers'])->toBe([['slug' => 'plex-home', 'name' => 'Plex Home']]);
});

it('names the connection of each server in the Plex libraries answer', function () {
    $connection = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-home', 'name' => 'Plex Home', 'base_url' => 'http://plex-home.example.invalid:32400']);
    Http::fake(['*' => Http::response(['MediaContainer' => ['Directory' => [['key' => '1', 'type' => 'movie', 'title' => 'Movies']]]], 200)]);
    $viewer = userWithPermissions(['catalog.browse', 'catalog.view_all']);

    $answer = $this->actingAs($viewer)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/plex-libraries')->assertOk();

    expect($answer->json('servers.0.connection'))->toBe(['id' => $connection->id, 'name' => 'Plex Home', 'slug' => 'plex-home'])
        ->and($answer->json('servers.0.libraries.0.title'))->toBe('Movies');
});
