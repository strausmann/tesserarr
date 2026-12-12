<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\MediaShares\InvalidMediaShare;
use App\MediaShares\MediaShare;
use App\MediaShares\PathMappings;
use App\MediaShares\SiteType;
use App\Satellites\Satellite;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The data model of a media share (task 17, Spec 16.1): a central share has a
| root path and nothing of a satellite; a satellite share has the name of its
| root and its satellite and no path. The model refuses a wrong shape before
| it writes, and the database's CHECK refuses it for any other writer. The
| path mappings are validated here and shown nowhere (Spec 16.17 e).
*/

function centralShare(array $overrides = []): MediaShare
{
    return MediaShare::query()->create([...['name' => 'Series', 'site_type' => 'central', 'root_path' => '/srv/media/tv'], ...$overrides]);
}

function satelliteShare(array $overrides = []): MediaShare
{
    // The satellite exists: media_shares.satellite_id has a foreign key since task 18.
    $satellite = Satellite::query()->firstOrCreate(['name' => 'Cellar NAS']);

    return MediaShare::query()->create([...['name' => 'Cellar', 'site_type' => 'satellite', 'satellite_id' => $satellite->id, 'root_name' => 'tv'], ...$overrides]);
}

it('keeps a central share with its root path', function () {
    $share = centralShare();

    expect($share->fresh()->site_type)->toBe(SiteType::Central)
        ->and($share->fresh()->root_path)->toBe('/srv/media/tv')
        ->and($share->fresh()->satellite_id)->toBeNull()
        ->and($share->fresh()->root_name)->toBeNull()
        ->and($share->fresh()->path_mappings)->toBeNull();
});

it('keeps a satellite share with the name of its root and no path', function () {
    $share = satelliteShare();

    expect($share->fresh()->site_type)->toBe(SiteType::Satellite)
        ->and($share->fresh()->satellite_id)->toBe(Satellite::query()->sole()->id)
        ->and($share->fresh()->root_name)->toBe('tv')
        ->and($share->fresh()->root_path)->toBeNull();
});

it('refuses a central share without an absolute root path', function (array $overrides) {
    expect(fn () => centralShare($overrides))->toThrow(InvalidMediaShare::class);
    expect(MediaShare::query()->count())->toBe(0);
})->with([
    'no path' => [['root_path' => null]],
    'empty path' => [['root_path' => '']],
    'relative path' => [['root_path' => 'media/tv']],
    'NUL byte' => [['root_path' => "/srv/media\0/tv"]],
    'a climb' => [['root_path' => '/srv/media/../tv']],
]);

it('refuses a central share that names a satellite or a root name', function (array $overrides) {
    expect(fn () => centralShare($overrides))->toThrow(InvalidMediaShare::class);
})->with([
    'satellite' => [['satellite_id' => 3]],
    'root name' => [['root_name' => 'tv']],
]);

it('refuses a satellite share without a satellite or a root name, or with a path', function (array $overrides) {
    expect(fn () => satelliteShare($overrides))->toThrow(InvalidMediaShare::class);
})->with([
    'no satellite' => [['satellite_id' => null]],
    'no root name' => [['root_name' => null]],
    'empty root name' => [['root_name' => '']],
    'a path' => [['root_path' => '/srv/media/tv']],
]);

it('refuses an unknown site type', function () {
    expect(fn () => MediaShare::query()->create(['name' => 'X', 'site_type' => 'cloud', 'root_path' => '/x']))->toThrow(ValueError::class);
});

it('refuses a wrong shape for a writer that skips the model, too', function (array $row) {
    expect(fn () => DB::table('media_shares')->insert([...['name' => 'Raw', 'created_at' => now(), 'updated_at' => now()], ...$row]))
        ->toThrow(QueryException::class, 'media_shares_site_shape');
})->with([
    'central without a path' => [['site_type' => 'central']],
    'central with a satellite' => [['site_type' => 'central', 'root_path' => '/x', 'satellite_id' => 1]],
    'satellite with a path' => [['site_type' => 'satellite', 'root_path' => '/x', 'satellite_id' => 1, 'root_name' => 'tv']],
    'satellite without a root name' => [['site_type' => 'satellite', 'satellite_id' => 1]],
    'another type' => [['site_type' => 'cloud', 'root_path' => '/x']],
]);

it('keeps a name once, without regard to case', function () {
    centralShare(['name' => 'Series']);

    expect(fn () => centralShare(['name' => 'SERIES', 'root_path' => '/srv/media/other']))->toThrow(QueryException::class, 'media_shares_name_lower_unique');
});

it('never puts the path mappings into an array or JSON form', function () {
    $share = centralShare(['path_mappings' => [['from' => '/srv/media/tv', 'to' => '/data/tv']]]);

    expect($share->fresh()->path_mappings)->toEqual([['from' => '/srv/media/tv', 'to' => '/data/tv']])
        ->and($share->fresh()->toArray())->not->toHaveKey('path_mappings')
        ->and($share->fresh()->toJson())->not->toContain('path_mappings')->not->toContain('/data/tv');
});

it('normalises path mappings: no trailing slash, no doubled slash', function () {
    $share = centralShare(['path_mappings' => [['from' => '/srv//media/tv/', 'to' => '/data/tv/']]]);

    expect($share->fresh()->path_mappings)->toEqual([['from' => '/srv/media/tv', 'to' => '/data/tv']]);
});

it('refuses path mappings that are no list of absolute prefix pairs', function (mixed $mappings) {
    expect(fn () => centralShare(['path_mappings' => $mappings]))->toThrow(InvalidMediaShare::class);
    expect(MediaShare::query()->count())->toBe(0);
})->with([
    'a string' => ['/srv'],
    'a map, not a list' => [['a' => ['from' => '/a', 'to' => '/b']]],
    'an entry that is no pair' => [['/a']],
    'a missing target' => [[['from' => '/a']]],
    'an extra key' => [[['from' => '/a', 'to' => '/b', 'service' => 'plex']]],
    'a relative source' => [[['from' => 'a', 'to' => '/b']]],
    'a relative target' => [[['from' => '/a', 'to' => 'b']]],
    'a climb in the source' => [[['from' => '/a/../b', 'to' => '/c']]],
    'a dot segment in the target' => [[['from' => '/a', 'to' => '/c/./d']]],
    'a NUL byte' => [[['from' => "/a\0", 'to' => '/b']]],
    'a number' => [[['from' => '/a', 'to' => 5]]],
    'an empty source' => [[['from' => '', 'to' => '/b']]],
    'the same source twice' => [[['from' => '/a', 'to' => '/b'], ['from' => '/a/', 'to' => '/c']]],
    'too many entries' => [array_map(fn (int $i) => ['from' => "/from/{$i}", 'to' => "/to/{$i}"], range(1, PathMappings::MAX_ENTRIES + 1))],
    'a path that is too long' => [[['from' => '/'.str_repeat('a', PathMappings::MAX_PATH_LENGTH), 'to' => '/b']]],
]);

it('accepts as many entries as the limit', function () {
    $mappings = array_map(fn (int $i) => ['from' => "/from/{$i}", 'to' => "/to/{$i}"], range(1, PathMappings::MAX_ENTRIES));

    expect(centralShare(['path_mappings' => $mappings])->fresh()->path_mappings)->toHaveCount(PathMappings::MAX_ENTRIES);
});

it('refuses a mapping set that skips the mutator, on update, too', function () {
    $share = centralShare();

    expect(fn () => $share->update(['path_mappings' => [['from' => 'x', 'to' => '/y']]]))->toThrow(InvalidMediaShare::class)
        ->and($share->fresh()->path_mappings)->toBeNull();
});

it('refuses to turn a central share into a satellite share by an update that leaves the path', function () {
    $share = centralShare();

    expect(fn () => $share->update(['site_type' => 'satellite', 'root_name' => 'tv', 'satellite_id' => 1]))->toThrow(InvalidMediaShare::class);
});
