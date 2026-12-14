<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\ArrReader;
use App\Connections\ArrRequestFailed;
use App\Connections\ConnectionKind;
use App\Connections\Dto\QualityProfile;
use App\Connections\Dto\RootFolder;
use App\Connections\Dto\Tag;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| What Tesserarr reads from Sonarr, Radarr and Prowlarr (task 20): the root
| folders, the quality profiles and the tags, with the key in the X-Api-Key
| header and nothing written. The answers below are shaped after the OpenAPI
| documents of the three projects, with made-up values:
|   Sonarr v4  https://sonarr.tv/docs/api/       RootFolderResource, QualityProfileResource, TagResource
|   Radarr v5  https://radarr.video/docs/api/    the same resources under /api/v3
|   Prowlarr   https://prowlarr.com/docs/api/    TagResource under /api/v1
| Every address and key is made up; the key marker is searched for in every
| request URL, exception and recorded state.
*/

function rootFolderBody(): array
{
    return [
        ['path' => '/data/tv', 'accessible' => true, 'freeSpace' => 1_073_741_824, 'unmappedFolders' => [['name' => 'Old', 'path' => '/data/tv/Old', 'relativePath' => 'Old']], 'id' => 1],
        ['path' => '/data/anime', 'accessible' => true, 'freeSpace' => 0, 'unmappedFolders' => [], 'id' => 2],
        // An unreachable folder has no free space to report.
        ['path' => '/data/gone', 'accessible' => false, 'unmappedFolders' => [], 'id' => 3],
    ];
}

function qualityProfileBody(): array
{
    return [
        ['id' => 1, 'name' => 'Any', 'upgradeAllowed' => false, 'cutoff' => 1, 'items' => [['quality' => ['id' => 1, 'name' => 'SDTV', 'source' => 'television', 'resolution' => 480], 'items' => [], 'allowed' => true]], 'minFormatScore' => 0, 'cutoffFormatScore' => 0, 'formatItems' => []],
        ['id' => 6, 'name' => 'HD-1080p', 'upgradeAllowed' => true, 'cutoff' => 7, 'items' => [], 'minFormatScore' => 0, 'cutoffFormatScore' => 0, 'formatItems' => []],
    ];
}

function tagBody(): array
{
    return [['id' => 1, 'label' => 'kids'], ['id' => 2, 'label' => 'anime']];
}

it('lists root folders with free space', function (ConnectionKind $kind) {
    Http::fake(['*' => Http::response(rootFolderBody(), 200)]);
    $connection = connectionOf($kind);

    $folders = app(ArrReader::class)->rootFolders($connection);

    expect($folders)->toHaveCount(3)
        ->and($folders[0])->toBeInstanceOf(RootFolder::class)
        ->and($folders[0]->path)->toBe('/data/tv')
        ->and($folders[0]->freeSpaceBytes)->toBe(1_073_741_824)
        // Nothing free is a number; a folder that reports nothing is not.
        ->and($folders[1]->freeSpaceBytes)->toBe(0)
        ->and($folders[2]->freeSpaceBytes)->toBeNull();
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_ends_with($r->url(), '/api/v3/rootfolder'));
    Http::assertSentCount(1);
})->with([ConnectionKind::Sonarr, ConnectionKind::Radarr]);

it('lists quality profiles and tags', function (ConnectionKind $kind, string $path) {
    Http::fake(['*qualityprofile' => Http::response(qualityProfileBody(), 200), '*tag' => Http::response(tagBody(), 200)]);
    $connection = connectionOf($kind);

    $tags = app(ArrReader::class)->tags($connection);

    expect($tags)->toHaveCount(2)
        ->and($tags[0])->toBeInstanceOf(Tag::class)
        ->and([$tags[0]->id, $tags[0]->label])->toBe([1, 'kids'])
        ->and([$tags[1]->id, $tags[1]->label])->toBe([2, 'anime']);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), $path));

    if ($kind !== ConnectionKind::Prowlarr) {
        $profiles = app(ArrReader::class)->qualityProfiles($connection);

        expect($profiles)->toHaveCount(2)
            ->and($profiles[0])->toBeInstanceOf(QualityProfile::class)
            ->and([$profiles[0]->id, $profiles[0]->name])->toBe([1, 'Any'])
            ->and([$profiles[1]->id, $profiles[1]->name])->toBe([6, 'HD-1080p']);
    }
})->with([
    'sonarr' => [ConnectionKind::Sonarr, '/api/v3/tag'],
    'radarr' => [ConnectionKind::Radarr, '/api/v3/tag'],
    'prowlarr' => [ConnectionKind::Prowlarr, '/api/v1/tag'],
]);

it('ignores unknown fields', function () {
    Http::fake([
        '*rootfolder' => Http::response([['path' => '/data/tv', 'freeSpace' => 5, 'future' => 'UPSTREAM-MARKER', 'unmappedFolders' => [['path' => 'UPSTREAM-MARKER']]]], 200),
        '*qualityprofile' => Http::response([['id' => 1, 'name' => 'Any', 'future' => 'UPSTREAM-MARKER', 'items' => [['x' => 'UPSTREAM-MARKER']]]], 200),
        '*tag' => Http::response([['id' => 1, 'label' => 'kids', 'future' => 'UPSTREAM-MARKER']], 200),
    ]);
    $connection = connectionOf();
    $reader = app(ArrReader::class);

    $read = [$reader->rootFolders($connection)[0], $reader->qualityProfiles($connection)[0], $reader->tags($connection)[0]];

    // The objects carry exactly the declared fields, so nothing the service adds can travel on to a page or an answer.
    expect(get_object_vars($read[0]))->toBe(['path' => '/data/tv', 'freeSpaceBytes' => 5])
        ->and(get_object_vars($read[1]))->toBe(['id' => 1, 'name' => 'Any'])
        ->and(get_object_vars($read[2]))->toBe(['id' => 1, 'label' => 'kids'])
        ->and(json_encode($read))->not->toContain('UPSTREAM-MARKER');
});

it('leaves out entries that are not what the service sends and cuts what is too long', function () {
    Http::fake([
        '*rootfolder' => Http::response([
            ['path' => '/data/ok', 'freeSpace' => 1],
            ['path' => '', 'freeSpace' => 1],
            ['path' => 7],
            ['freeSpace' => 1],
            'junk',
            ['path' => '/data/negative', 'freeSpace' => -5],
            ['path' => '/data/text', 'freeSpace' => 'lots'],
            ['path' => '/'.str_repeat('p', 5000)],
        ], 200),
        '*qualityprofile' => Http::response([['id' => 1, 'name' => 'Ok'], ['id' => '2', 'name' => 'String id'], ['id' => 3], ['id' => 4, 'name' => ''], ['id' => 5, 'name' => str_repeat('n', 500)]], 200),
        '*tag' => Http::response([['id' => 1, 'label' => 'ok'], ['label' => 'no id'], ['id' => 2, 'label' => ''], ['id' => 3, 'label' => str_repeat('l', 500)]], 200),
    ]);
    $connection = connectionOf();
    $reader = app(ArrReader::class);

    expect(array_map(fn (RootFolder $f) => [$f->path, $f->freeSpaceBytes], $reader->rootFolders($connection)))
        ->toBe([['/data/ok', 1], ['/data/negative', null], ['/data/text', null]])
        ->and(array_map(fn (QualityProfile $p) => strlen($p->name), $reader->qualityProfiles($connection)))->toBe([2, 200])
        ->and(array_map(fn (Tag $t) => strlen($t->label), $reader->tags($connection)))->toBe([2, 200]);
});

it('sends the key in the X-Api-Key header and never in the url', function (ConnectionKind $kind) {
    Http::fake(['*' => Http::response([], 200)]);
    $connection = connectionOf($kind);

    app(ArrReader::class)->tags($connection);

    Http::assertSent(fn (Request $r) => $r->hasHeader('X-Api-Key', CONNECTION_KEY_MARKER)
        && ! str_contains($r->url(), '?')
        && ! str_contains($r->url(), CONNECTION_KEY_MARKER)
        && ! str_contains(strtolower($r->url()), 'apikey'));
})->with([ConnectionKind::Sonarr, ConnectionKind::Radarr, ConnectionKind::Prowlarr]);

it('reads only tags from prowlarr', function () {
    Http::fake(['*' => Http::response([], 200)]);
    $prowlarr = connectionOf(ConnectionKind::Prowlarr);

    expect(fn () => app(ArrReader::class)->rootFolders($prowlarr))->toThrow(LogicException::class)
        ->and(fn () => app(ArrReader::class)->qualityProfiles($prowlarr))->toThrow(LogicException::class);
    Http::assertNothingSent();
});

it('refuses a connection that is not an arr app', function (ConnectionKind $kind) {
    Http::fake(['*' => Http::response([], 200)]);

    expect(fn () => app(ArrReader::class)->tags(connectionOf($kind)))->toThrow(LogicException::class);
    Http::assertNothingSent();
})->with([ConnectionKind::Plex, ConnectionKind::Syncthing]);

it('throws ArrRequestFailed with a classified reason on 5xx', function (int $status) {
    Http::fake(['*' => Http::response('UPSTREAM-MARKER stack trace http://secret-host.example.invalid', $status)]);

    try {
        app(ArrReader::class)->rootFolders(connectionOf());
        $this->fail('no exception');
    } catch (ArrRequestFailed $e) {
        expect($e->errorClass)->toBe('bad_status')
            ->and($e->getMessage())->not->toContain('UPSTREAM-MARKER')->not->toContain('secret-host')
            ->and($e->getMessage())->toContain('bad_status');
    }
})->with([500, 502, 503, 404]);

it('classifies a refused key and marks the connection', function () {
    Http::fake(['*' => Http::response('UPSTREAM-MARKER', 401)]);
    $connection = connectionOf();

    try {
        app(ArrReader::class)->tags($connection);
        $this->fail('no exception');
    } catch (ArrRequestFailed $e) {
        expect($e->errorClass)->toBe('unauthorized')->and($e->getMessage())->not->toContain('UPSTREAM-MARKER');
    }

    expect($connection->fresh()->lastState())->toBe('unauthorized');
});

it('classifies a redirect without following it', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'http://elsewhere.example.invalid/api/v3/tag'])]);

    try {
        app(ArrReader::class)->tags(connectionOf());
        $this->fail('no exception');
    } catch (ArrRequestFailed $e) {
        expect($e->errorClass)->toBe('redirected');
    }
    Http::assertSentCount(1);
});

it('refuses an answer that is not a list', function (string $body) {
    Http::fake(['*' => Http::response($body, 200)]);

    try {
        app(ArrReader::class)->tags(connectionOf());
        $this->fail('no exception');
    } catch (ArrRequestFailed $e) {
        expect($e->errorClass)->toBe('bad_response')->and($e->getMessage())->not->toContain('UPSTREAM-MARKER');
    }
})->with(['not json' => 'UPSTREAM-MARKER', 'an object' => '{"message":"UPSTREAM-MARKER"}', 'a string' => '"UPSTREAM-MARKER"']);

it('throws on network error without leaking the url query', function (string $message, string $class) {
    Http::fake(fn () => throw new ConnectionException($message));

    try {
        app(ArrReader::class)->tags(connectionOf());
        $this->fail('no exception');
    } catch (ArrRequestFailed $e) {
        expect($e->errorClass)->toBe($class)
            ->and($e->getMessage())->not->toContain(CONNECTION_KEY_MARKER)->not->toContain('secret-host')->not->toContain('apikey')
            ->and($e->getPrevious())->toBeNull()
            ->and($e->getTraceAsString())->not->toContain(CONNECTION_KEY_MARKER);
    }
})->with([
    'refused' => ['cURL error 7: Failed to connect to secret-host.example.invalid port 8989 for http://secret-host.example.invalid:8989/api/v3/tag?apikey='.CONNECTION_KEY_MARKER, 'connect_failed'],
    'timeout' => ['cURL error 28: Operation timed out for http://secret-host.example.invalid:8989/api/v3/tag?apikey='.CONNECTION_KEY_MARKER, 'timeout'],
]);

it('does not send a request without a key', function () {
    Http::fake(['*' => Http::response([], 200)]);
    $connection = connectionOf(ConnectionKind::Sonarr, ['api_key' => null]);

    try {
        app(ArrReader::class)->tags($connection);
        $this->fail('no exception');
    } catch (ArrRequestFailed $e) {
        expect($e->errorClass)->toBe('no_key');
    }
    Http::assertNothingSent();
});

it('does not send a request to an address that is not allowed', function () {
    Http::fake(['*' => Http::response([], 200)]);
    $connection = connectionOf(ConnectionKind::Sonarr);
    $connection->forceFill(['base_url' => 'http://user:pw@x.example.invalid'])->saveQuietly();

    try {
        app(ArrReader::class)->tags($connection);
        $this->fail('no exception');
    } catch (ArrRequestFailed $e) {
        expect($e->errorClass)->toBe('invalid_address');
    }
    Http::assertNothingSent();
});

it('never writes to the service', function () {
    Http::fake(['*' => Http::response([], 200)]);
    $connection = connectionOf();
    $reader = app(ArrReader::class);

    $reader->rootFolders($connection);
    $reader->qualityProfiles($connection);
    $reader->tags($connection);

    Http::assertSentCount(3);
    Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
});
