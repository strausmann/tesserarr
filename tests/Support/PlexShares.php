<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers of the import from Plex (task 22b). Loaded by tests/Pest.php.
*/

use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\MediaShares\Plex\PlexImportPrefix;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/** A `GET /library/sections` answer. @param list<array<string, mixed>> $directories */
function plexSections(array $directories): array
{
    return ['MediaContainer' => ['size' => count($directories), 'Directory' => $directories]];
}

/** A library as Plex lists it; every location is a path in the namespace of the Plex server. @param list<string> $locations */
function plexLibrary(string $key, string $title, string $type, array $locations): array
{
    return ['key' => $key, 'type' => $type, 'title' => $title, 'Location' => array_map(fn (string $path) => ['id' => 1, 'path' => $path], $locations)];
}

/** One Plex connection whose server answers with $libraries. @param list<array<string, mixed>> $libraries */
function plexServerWith(array $libraries, array $overrides = []): Connection
{
    Http::fake(['*' => Http::response(plexSections($libraries), 200)]);

    return connectionOf(ConnectionKind::Plex, [...['slug' => 'plex-main', 'name' => 'Plex Main', 'base_url' => 'http://plex-main.example.invalid:32400'], ...$overrides]);
}

/** The libraries `1`, `2` and `3` of a server: the origins an import row may name. @return list<array<string, mixed>> */
function plexLibraryKeys(): array
{
    return [
        plexLibrary('1', 'Movies', 'movie', ['/data/media/Movies']),
        plexLibrary('2', 'Shows', 'show', ['/data/media/Shows']),
        plexLibrary('3', 'Music', 'artist', ['/data/media/Music']),
    ];
}

function plexTimeout(): Closure
{
    return fn () => throw new ConnectionException('cURL error 28: Operation timed out https://secret-host.example.invalid '.CONNECTION_KEY_MARKER);
}

/** The session API as the interface calls it. */
function sessionApi(User $user): SessionApiCaller
{
    return new SessionApiCaller($user);
}

final class SessionApiCaller
{
    public function __construct(private readonly User $user) {}

    /** @param array<string, mixed> $body */
    public function post(string $uri, array $body = []): TestResponse
    {
        return test()->actingAs($this->user)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/'.$uri, $body);
    }

    public function get(string $uri): TestResponse
    {
        return test()->actingAs($this->user)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/'.$uri);
    }

    public function delete(string $uri): TestResponse
    {
        return test()->actingAs($this->user)->withHeader('X-Requested-With', 'tesserarr')->deleteJson('/api/v1/app/'.$uri);
    }
}

function plexOperator(): User
{
    return User::factory()->operator()->create();
}

/** A folder here that a pair maps the Plex folder `/data/media/<name>` to. */
function mappedFolder(int $connectionId, string $name): string
{
    $root = mediaShareRoot($name);
    PlexImportPrefix::query()->firstOrCreate(['connection_id' => $connectionId, 'plex_prefix' => '/data/media'], ['local_prefix' => dirname($root)]);

    return $root;
}
