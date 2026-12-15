<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\ConnectionKind;
use App\MediaShares\Plex\PlexImportPrefix;
use App\MediaShares\Plex\PlexPathTranslator;

/*
| The pairs of the import from Plex (task 22b): the folder as the Plex server names it and as Tesserarr
| sees it. The longest pair on path segments wins; a draft pair counts for one request only.
*/

function storePair(int $connectionId, string $from, string $to): void
{
    PlexImportPrefix::query()->create(['connection_id' => $connectionId, 'plex_prefix' => $from, 'local_prefix' => $to]);
}

it('translates with the longest path-segment prefix', function () {
    $plex = connectionOf(ConnectionKind::Plex);
    storePair($plex->id, '/data', '/srv/all');
    storePair($plex->id, '/data/media', '/srv/media');
    storePair($plex->id, '/data/media/kids', '/mnt/kids');
    $translator = app(PlexPathTranslator::class);

    expect($translator->apply($plex->id, '/data/media/kids/Cartoons'))->toBe('/mnt/kids/Cartoons')
        ->and($translator->apply($plex->id, '/data/media/Movies'))->toBe('/srv/media/Movies')
        ->and($translator->apply($plex->id, '/data/other'))->toBe('/srv/all/other')
        ->and($translator->apply($plex->id, '/data/media'))->toBe('/srv/media');
});

it('does not treat /data/media2 as under /data/media', function () {
    $plex = connectionOf(ConnectionKind::Plex);
    storePair($plex->id, '/data/media', '/srv/media');

    expect(app(PlexPathTranslator::class)->apply($plex->id, '/data/media2/Movies'))->toBeNull()
        ->and(app(PlexPathTranslator::class)->apply($plex->id, '/data/media/Movies'))->toBe('/srv/media/Movies');
});

it('returns nothing when no pair matches or the path is not clean', function () {
    $plex = connectionOf(ConnectionKind::Plex);
    storePair($plex->id, '/data/media', '/srv/media');

    expect(app(PlexPathTranslator::class)->apply($plex->id, '/elsewhere/Movies'))->toBeNull()
        ->and(app(PlexPathTranslator::class)->apply($plex->id, 'D:\\Media\\Movies'))->toBeNull();
});

it('keeps the pairs of one connection from another', function () {
    $a = connectionOf(ConnectionKind::Plex);
    $b = connectionOf(ConnectionKind::Plex);
    storePair($a->id, '/data', '/srv/a');

    expect(app(PlexPathTranslator::class)->apply($b->id, '/data/Movies'))->toBeNull();
});

it('prefers a draft pair over a stored one only within the request', function () {
    $plex = connectionOf(ConnectionKind::Plex);
    storePair($plex->id, '/data/media', '/srv/stored');
    $translator = app(PlexPathTranslator::class);

    expect($translator->apply($plex->id, '/data/media/Movies', [['from' => '/data/media', 'to' => '/srv/draft']]))->toBe('/srv/draft/Movies')
        ->and($translator->apply($plex->id, '/data/media/Movies'))->toBe('/srv/stored/Movies')
        ->and(PlexImportPrefix::query()->sole()->local_prefix)->toBe('/srv/stored');
});

it('derives the shortest pair by removing identical trailing segments', function () {
    expect(PlexPathTranslator::derive('/data/media/Movies', '/srv/library/Movies'))->toBe(['from' => '/data/media', 'to' => '/srv/library'])
        ->and(PlexPathTranslator::derive('/data/media/tv/Kids', '/mnt/tv/Kids'))->toBe(['from' => '/data/media', 'to' => '/mnt']);
});

it('keeps one segment on each side when everything else is equal', function () {
    // "/Movies" has one segment: nothing may be taken off it.
    expect(PlexPathTranslator::derive('/Movies', '/mnt/Movies'))->toBe(['from' => '/Movies', 'to' => '/mnt/Movies'])
        ->and(PlexPathTranslator::derive('/a/b', '/a/b'))->toBe(['from' => '/a', 'to' => '/a']);
});

it('keeps the whole paths as the pair when no trailing segment matches', function () {
    expect(PlexPathTranslator::derive('/data/media/Movies', '/srv/library/Films'))->toBe(['from' => '/data/media/Movies', 'to' => '/srv/library/Films']);
});

it('lists the pairs of a connection, oldest first', function () {
    $plex = connectionOf(ConnectionKind::Plex);
    storePair($plex->id, '/b', '/x');
    storePair($plex->id, '/a', '/y');

    $pairs = app(PlexPathTranslator::class)->pairs($plex->id);

    expect(array_column($pairs, 'from'))->toBe(['/b', '/a'])
        ->and($pairs[0])->toHaveKeys(['id', 'from', 'to']);
});
