<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the grant tests (task 21): a media share with an index of
| folders, grants on it, and a user whose requests look like a session to the
| Authorizer. Loaded by tests/Pest.php.
*/

use App\Catalog\Grant;
use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\Indexing\IndexWriter;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

/** A friend: signed-in account with the built-in role "user" (catalog.browse). */
function catalogFriend(): User
{
    return User::factory()->withRole('user')->create();
}

/**
 * An account whose only role carries exactly $permissions (catalogue names).
 *
 * @param  list<string>  $permissions
 */
function userWithPermissions(array $permissions): User
{
    $role = Role::query()->create(['name' => 'role-'.bin2hex(random_bytes(4)), 'guard_name' => 'web']);
    $role->givePermissionTo($permissions);

    return User::factory()->withRole($role->name)->create();
}

/**
 * Makes the Authorizer see $user as signed in through a page of the `web`
 * group, which is what a request of the interface looks like. Outside a
 * route the Authorizer does not count a session as a credential.
 */
function asSession(User $user): User
{
    test()->actingAs($user, 'web');
    $route = new Route('GET', '/_catalog-test', static fn () => null);
    $route->middleware('web');
    app('request')->setRouteResolver(static fn () => $route);

    return $user;
}

/**
 * A central share with the index of $folders. Every ancestor of a folder is
 * indexed too (and the root), as a scan would leave it.
 *
 * @param  list<string>  $folders  clean relative paths
 */
function indexedShare(array $folders, string $name = 'Series'): MediaShare
{
    $share = indexShare(mediaShareRoot(), $name);
    indexFolders($share, $folders);

    return $share;
}

/**
 * @param  list<string>  $folders
 */
function indexFolders(MediaShare $share, array $folders, int $size = 1000): void
{
    $all = [''];
    foreach ($folders as $folder) {
        $path = '';
        foreach (explode('/', $folder) as $segment) {
            $path = $path === '' ? $segment : $path.'/'.$segment;
            $all[] = $path;
        }
    }

    $entries = [];
    foreach (array_values(array_unique($all)) as $path) {
        $entries[] = new FolderIndexEntry($path, 0, 0, $size, 1_700_000_000);
    }

    app(IndexWriter::class)->apply($share, $entries, '', false);
}

/** A rule: $user's grant on $path, or the default grant when $user is null. */
function grantOn(MediaShare $share, ?User $user, string $path): Grant
{
    return Grant::query()->firstOrCreate([
        'media_share_id' => $share->id,
        'user_id' => $user?->id,
        'relative_path' => $path,
    ]);
}

/** Calls the level endpoint of the interface as $user. */
function getLevel(User $user, MediaShare $share, array $query = []): TestResponse
{
    return test()->actingAs($user)->withHeader('X-Requested-With', 'tesserarr')
        ->getJson('/api/v1/app/catalog/shares/'.$share->id.'/level?'.http_build_query($query));
}

/**
 * @param  TestResponse  $response
 * @return list<string>
 */
function levelNames($response): array
{
    return array_map(fn (array $entry) => $entry['name'], $response->json('entries'));
}

/**
 * Sets sizes and times of indexed folders: path => [size, mtime epoch].
 *
 * @param  array<string, array{int, int}>  $values
 */
function setFolderValues(MediaShare $share, array $values): void
{
    foreach ($values as $path => [$size, $mtime]) {
        FolderIndex::query()->where('media_share_id', $share->id)->where('path', $path)
            ->update(['size_bytes' => $size, 'mtime' => gmdate('Y-m-d H:i:sO', $mtime)]);
    }
}
