<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\ConnectionKind;
use App\Connections\Plex\PlexLibrary;
use App\Connections\Plex\PlexReader;
use App\Connections\Plex\PlexUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| What Tesserarr reads from a Plex server (task 19): the libraries and the
| folders they point at, with the token in a header, nothing written. A server
| is one connection; the libraries are told apart by the connection and the
| key of the section (`connection_id:key`), because two servers both have a
| section "1".
*/

function sections(array $directories): array
{
    return ['MediaContainer' => ['size' => count($directories), 'Directory' => $directories]];
}

it('reads the libraries of a server with their folders', function () {
    Http::fake(['*' => Http::response(sections([
        ['key' => '1', 'type' => 'movie', 'title' => 'Movies', 'agent' => 'tv.plex.agents.movie', 'Location' => [['id' => 11, 'path' => '/data/movies']]],
        ['key' => '2', 'type' => 'show', 'title' => 'Shows', 'Location' => [['id' => 12, 'path' => '/data/tv'], ['id' => 13, 'path' => '/data/tv-kids']]],
        ['key' => '3', 'type' => 'artist', 'title' => 'Music'],
    ]), 200)]);
    $plex = connectionOf(ConnectionKind::Plex);

    $libraries = app(PlexReader::class)->libraries($plex);

    expect($libraries)->toHaveCount(3)
        ->and($libraries[0])->toBeInstanceOf(PlexLibrary::class)
        ->and($libraries[0]->id())->toBe($plex->id.':1')
        ->and($libraries[0]->title)->toBe('Movies')
        ->and($libraries[0]->type)->toBe('movie')
        ->and($libraries[0]->locations)->toBe(['/data/movies'])
        ->and($libraries[1]->locations)->toBe(['/data/tv', '/data/tv-kids'])
        ->and($libraries[2]->locations)->toBe([]);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/library/sections') && $r->hasHeader('X-Plex-Token', CONNECTION_KEY_MARKER) && $r->method() === 'GET');
    Http::assertSentCount(1);
});

it('groups plex libraries by server in the catalog', function () {
    Http::fake([
        'plex-a.example.invalid*' => Http::response(sections([['key' => '1', 'type' => 'movie', 'title' => 'Movies']]), 200),
        'plex-b.example.invalid*' => Http::response(sections([['key' => '1', 'type' => 'movie', 'title' => 'Films'], ['key' => '2', 'type' => 'show', 'title' => 'Series']]), 200),
        'plex-c.example.invalid*' => Http::response('', 500),
    ]);
    $a = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-a', 'name' => 'Plex A', 'base_url' => 'http://plex-a.example.invalid:32400']);
    $b = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-b', 'name' => 'Plex B', 'base_url' => 'http://plex-b.example.invalid:32400']);
    $c = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-c', 'name' => 'Plex C', 'base_url' => 'http://plex-c.example.invalid:32400']);
    connectionOf(ConnectionKind::Sonarr);   // not a Plex: never asked

    $groups = app(PlexReader::class)->byServer();

    expect(array_map(fn (array $g) => $g['connection']->slug, $groups))->toBe(['plex-a', 'plex-b', 'plex-c'])
        ->and(array_map(fn (PlexLibrary $l) => $l->id(), $groups[0]['libraries']))->toBe([$a->id.':1'])
        // The same section key on another server is another library.
        ->and(array_map(fn (PlexLibrary $l) => $l->id(), $groups[1]['libraries']))->toBe([$b->id.':1', $b->id.':2'])
        // A server that fails is a group with its error class, not a hole in the list and not its text.
        ->and($groups[2]['libraries'])->toBe([])
        ->and($groups[2]['error'])->toBe('bad_status')
        ->and($groups[0]['error'])->toBeNull()
        ->and($c->fresh())->not->toBeNull();
    Http::assertSentCount(3);
});

it('marks the connection reauth_required when plex answers 401', function () {
    Http::fake(['*' => Http::response('UPSTREAM-MARKER', 401)]);
    $plex = connectionOf(ConnectionKind::Plex);

    try {
        app(PlexReader::class)->libraries($plex);
        $this->fail('no exception');
    } catch (PlexUnavailable $e) {
        expect($e->errorClass)->toBe('reauth_required')->and($e->getMessage())->not->toContain('UPSTREAM-MARKER');
    }

    expect($plex->fresh()->reauthRequired())->toBeTrue();
});

it('refuses a library list that is not what plex sends, without passing it on', function (string $body) {
    Http::fake(['*' => Http::response($body, 200)]);

    try {
        app(PlexReader::class)->libraries(connectionOf(ConnectionKind::Plex));
        $this->fail('no exception');
    } catch (PlexUnavailable $e) {
        expect($e->errorClass)->toBe('bad_response')->and($e->getMessage())->not->toContain('UPSTREAM-MARKER');
    }
})->with(['not json' => 'UPSTREAM-MARKER', 'no container' => '{"x":"UPSTREAM-MARKER"}', 'directory not a list' => '{"MediaContainer":{"Directory":"UPSTREAM-MARKER"}}']);

it('leaves out what is not a library and cuts what is too long', function () {
    Http::fake(['*' => Http::response(sections([
        ['key' => '1', 'type' => 'movie', 'title' => 'Fine', 'Location' => [['path' => '/data/a'], ['path' => 7], ['nope' => 1], 'text']],
        ['type' => 'movie', 'title' => 'No key'],
        'junk',
        ['key' => '2', 'type' => 'show', 'title' => str_repeat('t', 500)],
    ]), 200)]);

    $libraries = app(PlexReader::class)->libraries(connectionOf(ConnectionKind::Plex));

    expect(array_map(fn (PlexLibrary $l) => $l->title === 'Fine' ? 'Fine' : strlen($l->title), $libraries))->toBe(['Fine', 200])
        ->and($libraries[0]->locations)->toBe(['/data/a']);
});

it('takes control and direction characters out of a title and keeps the joiners of a script', function () {
    Http::fake(['*' => Http::response(sections([
        ['key' => '1', 'type' => 'movie', 'title' => "Films\u{202E}\u{2066}\u{0007}\u{200F}\nand\tmore"],
        ['key' => '2', 'type' => 'movie', 'title' => "a\u{200C}b \u{1F468}\u{200D}\u{1F469}"],
    ]), 200)]);

    $libraries = app(PlexReader::class)->libraries(connectionOf(ConnectionKind::Plex));

    expect($libraries[0]->title)->toBe('Films and more')
        ->and($libraries[1]->title)->toBe("a\u{200C}b \u{1F468}\u{200D}\u{1F469}");
});

it('never writes to the server', function () {
    Http::fake(['*' => Http::response(sections([]), 200)]);

    app(PlexReader::class)->libraries(connectionOf(ConnectionKind::Plex));

    Http::assertSent(fn (Request $r) => $r->method() === 'GET');
    Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
});

it('names why a server cannot be reached, never quoting the transport message', function (string $message, string $class) {
    Http::fake(fn () => throw new ConnectionException($message.' https://secret-host.example.invalid '.CONNECTION_KEY_MARKER));
    $plex = connectionOf(ConnectionKind::Plex);

    try {
        app(PlexReader::class)->libraries($plex);
        $this->fail('no exception');
    } catch (PlexUnavailable $e) {
        expect($e->errorClass)->toBe($class)->and($e->getMessage())->not->toContain('secret-host')->not->toContain(CONNECTION_KEY_MARKER);
    }
})->with([
    ['cURL error 6: Could not resolve host', 'dns_failed'],
    ['cURL error 7: Failed to connect: Connection refused', 'refused'],
    ['cURL error 60: SSL certificate problem', 'tls_failed'],
    ['cURL error 28: Operation timed out', 'timeout'],
]);
