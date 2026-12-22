<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Connections\ConnectionKind;
use App\MediaShares\MediaShare;
use App\MediaShares\Plex\PlexImportPrefix;
use Illuminate\Support\Facades\Http;

/*
| The proposal of media shares from the libraries of a Plex server (task 22b): one row per folder a library
| points at, the folder here worked out from the remembered pairs, and what the server says about every row
| (readable, unmapped, forbidden, already a share, …). The file system's answer is never repeated.
*/

it('lists every library of the server with its folders', function () {
    $plex = plexServerWith([
        plexLibrary('1', 'Movies', 'movie', ['/data/media/Movies']),
        plexLibrary('2', 'Shows', 'show', ['/data/media/Shows']),
        plexLibrary('3', 'Music', 'artist', ['/data/media/Music']),
    ]);

    $answer = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->assertOk();

    expect($answer->json('connection'))->toBe(['id' => $plex->id, 'slug' => 'plex-main', 'name' => 'Plex Main'])
        ->and(array_column($answer->json('libraries'), 'title'))->toBe(['Movies', 'Shows', 'Music'])
        ->and($answer->json('error'))->toBeNull()
        ->and($answer->json('prefixes'))->toBe([]);
    Http::assertSentCount(1);
});

it('makes one row per location of a library', function () {
    $plex = plexServerWith([plexLibrary('2', 'Shows', 'show', ['/data/media/tv', '/data/media/tv-kids'])]);

    $folders = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders');

    expect(array_column($folders, 'plex_path'))->toBe(['/data/media/tv', '/data/media/tv-kids'])
        // Several folders: the name of the folder is behind the title.
        ->and(array_column($folders, 'suggested_name'))->toBe(['Shows (tv)', 'Shows (tv-kids)']);
});

it('suggests the content kind from the plex type', function (string $type, string $kind) {
    $plex = plexServerWith([plexLibrary('1', 'Library', $type, ['/data/media/x'])]);

    expect(sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.suggested_kind'))->toBe($kind);
})->with([['movie', 'movies'], ['show', 'series'], ['artist', 'music'], ['photo', 'other'], ['', 'other']]);

it('shows a location that is not a clean absolute path as invalid and keeps the library', function () {
    $plex = plexServerWith([plexLibrary('1', 'Windows Movies', 'movie', ['D:\\Media\\Movies', '/data/media/../escape'])]);

    $library = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0');

    expect($library['title'])->toBe('Windows Movies')
        ->and(array_column($library['folders'], 'state'))->toBe(['invalid', 'invalid'])
        ->and($library['folders'][0]['local_path'])->toBeNull();
});

it('translates a folder with a stored pair and checks the translated path', function () {
    $plex = plexServerWith([plexLibrary('1', 'Movies', 'movie', ['/data/media/Movies'])]);
    $local = mappedFolder($plex->id, 'Movies');

    $folder = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    expect($folder['local_path'])->toBe($local)
        ->and($folder['source'])->toBe('stored')
        ->and($folder['state'])->toBe('readable');
});

it('checks the translated path and reports unreadable without the file system answer', function () {
    $plex = plexServerWith([plexLibrary('1', 'Movies', 'movie', ['/data/media/Movies'])]);
    PlexImportPrefix::query()->create(['connection_id' => $plex->id, 'plex_prefix' => '/data/media', 'local_prefix' => '/srv/does-not-exist-22b']);

    $answer = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug);
    $folder = $answer->json('libraries.0.folders.0');

    expect($folder['state'])->toBe('unreadable')
        ->and($folder['local_path'])->toBe('/srv/does-not-exist-22b/Movies')
        // Only the state: no word of the file system, and no stack of what failed.
        ->and($answer->getContent())->not->toContain('No such file')->not->toContain('Permission denied')->not->toContain('realpath');
});

it('reports unmapped when no pair matches and the plex path itself is not readable', function () {
    $plex = plexServerWith([plexLibrary('1', 'Movies', 'movie', ['/data/media/Movies'])]);

    $folder = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    expect($folder['state'])->toBe('unmapped')
        ->and($folder['local_path'])->toBeNull()
        ->and($folder['source'])->toBe('none');
});

it('uses the plex path itself only as a prefill and shows source identity', function () {
    $folder = mediaShareRoot('Movies');
    $plex = plexServerWith([plexLibrary('1', 'Movies', 'movie', [$folder])]);

    $row = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    // The same path here: offered in the field, never ticked (the page ticks nothing), and marked as a guess.
    expect($row['local_path'])->toBe($folder)
        ->and($row['source'])->toBe('identity')
        ->and($row['state'])->toBe('readable');
});

it('prefers a plex folder that is readable at the same path over a stored pair', function () {
    // ADR-0020 rule 4: a readable identical path first. The stored pair would point at a folder that does not exist
    // (or at another one); the folder here is the one the server can read.
    $folder = mediaShareRoot('Movies');
    $plex = plexServerWith([plexLibrary('1', 'Movies', 'movie', [$folder])]);
    PlexImportPrefix::query()->create(['connection_id' => $plex->id, 'plex_prefix' => dirname($folder), 'local_prefix' => '/srv/does-not-exist-22b']);

    $row = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    expect($row['local_path'])->toBe($folder)
        ->and($row['source'])->toBe('identity')
        ->and($row['state'])->toBe('readable');
});

it('recognises an existing share by its real path and locks the row', function () {
    $folder = mediaShareRoot('Movies');
    MediaShare::query()->create(['name' => 'Films', 'site_type' => 'central', 'root_path' => $folder]);
    $plex = plexServerWith([plexLibrary('1', 'Movies', 'movie', [$folder])]);

    $row = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    expect($row['state'])->toBe('already_share')
        ->and($row['existing_share'])->toBe('Films');
});

it('recognises a symlinked path as the same folder', function () {
    $folder = mediaShareRoot('Movies');
    $link = dirname($folder).'/movies-link';
    symlink($folder, $link);
    MediaShare::query()->create(['name' => 'Films', 'site_type' => 'central', 'root_path' => $folder]);
    $plex = plexServerWith([plexLibrary('1', 'Movies', 'movie', [$link])]);

    $row = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    // The text differs, the folder is the same: the comparison is on the real path.
    expect($row['state'])->toBe('already_share');
});

it('warns about a path inside or above an existing share but allows it', function () {
    $above = mediaShareRoot();
    $inside = $above.'/Movies';
    mkdir($inside);
    MediaShare::query()->create(['name' => 'Inside', 'site_type' => 'central', 'root_path' => $inside]);
    $plex = plexServerWith([plexLibrary('1', 'Everything', 'movie', [$above]), plexLibrary('2', 'Deeper', 'movie', [$inside.'/..'])]);

    $folders = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders');

    expect($folders[0]['state'])->toBe('overlaps_share')
        ->and($folders[0]['existing_share'])->toBe('Inside');
});

it('refuses a folder on the forbidden roots in the proposal', function (string $path) {
    $plex = plexServerWith([plexLibrary('1', 'System', 'movie', [$path])]);

    expect(sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0.state'))->toBe('forbidden_root');
})->with(['/etc', '/var', '/usr/share', '/']);

it('blocks two rows that point at the same real path', function () {
    $folder = mediaShareRoot('Movies');
    $link = dirname($folder).'/movies-link';
    symlink($folder, $link);
    $plex = plexServerWith([]);

    $rows = sessionApi(plexOperator())->post('media-shares/plex/'.$plex->slug.'/check', ['rows' => [
        ['plex_path' => '/a', 'local_path' => $folder, 'name' => 'One'],
        ['plex_path' => '/b', 'local_path' => $link, 'name' => 'Two'],
        ['plex_path' => '/c', 'local_path' => mediaShareRoot('Other'), 'name' => 'Three'],
    ]])->assertOk()->json('rows');

    expect(array_column($rows, 'state'))->toBe(['duplicate_in_request', 'duplicate_in_request', 'readable']);
});

it('refuses a translated path outside the configured allowed roots', function () {
    $folder = mediaShareRoot('Movies');
    config(['tesserarr.share_roots' => '/srv/allowed-only']);
    $plex = plexServerWith([]);

    $rows = sessionApi(plexOperator())->post('media-shares/plex/'.$plex->slug.'/check', ['rows' => [['plex_path' => '/a', 'local_path' => $folder, 'name' => 'One']]])
        ->assertOk()->json('rows');

    expect($rows[0]['state'])->toBe('outside_allowed_roots');
});

it('flags a taken name', function () {
    MediaShare::query()->create(['name' => 'Movies', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    $plex = plexServerWith([plexLibrary('1', 'movies', 'movie', ['/data/media/Movies'])]);

    $folder = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    // Not renumbered on its own: the operator decides, and the case does not matter.
    expect($folder['suggested_name'])->toBe('movies')
        ->and($folder['name_state'])->toBe('taken');
});

it('flags two rows with the same name in one request', function () {
    $plex = plexServerWith([]);

    $rows = sessionApi(plexOperator())->post('media-shares/plex/'.$plex->slug.'/check', ['rows' => [
        ['plex_path' => '/a', 'local_path' => mediaShareRoot('A'), 'name' => 'Same'],
        ['plex_path' => '/b', 'local_path' => mediaShareRoot('B'), 'name' => 'same'],
        ['plex_path' => '/c', 'local_path' => mediaShareRoot('C'), 'name' => 'Other'],
    ]])->json('rows');

    expect(array_column($rows, 'name_state'))->toBe(['duplicate_in_request', 'duplicate_in_request', 'ok']);
});

it('cleans control characters from the default name and re-validates after truncation', function () {
    $title = "  Movies\u{0007}\n\t  Night\u{202E}  ".str_repeat('x', 100);
    $plex = plexServerWith([plexLibrary('1', $title, 'movie', ['/data/media/Movies'])]);

    $folder = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    expect($folder['suggested_name'])->toStartWith('Movies Night')
        ->and(mb_strlen($folder['suggested_name']))->toBeLessThanOrEqual(80)
        ->and($folder['suggested_name'])->not->toMatch('/\p{C}/u')
        ->and($folder['name_state'])->toBe('ok');
});

it('flags a name that looks like an email address', function () {
    $plex = plexServerWith([plexLibrary('1', 'alice@example.org', 'movie', ['/data/media/Movies'])]);

    $folder = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    expect($folder['name_state'])->toBe('invalid');
});

it('uses the fallback name when nothing is left after cleaning', function () {
    $plex = plexServerWith([plexLibrary('7', "\u{0007}\u{200B}", 'movie', ['/data/media/Movies'])]);

    $folder = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->json('libraries.0.folders.0');

    expect($folder['suggested_name'])->toBe('Plex library 7')
        ->and($folder['name_state'])->toBe('ok');
});

it('answers a classified error for a server that times out and still lists the other servers', function () {
    $good = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-good', 'name' => 'Plex Good', 'base_url' => 'http://plex-good.example.invalid:32400']);
    $slow = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-slow', 'name' => 'Plex Slow', 'base_url' => 'http://plex-slow.example.invalid:32400']);
    Http::fake(['plex-slow.example.invalid*' => plexTimeout(), '*' => Http::response(plexSections([plexLibrary('1', 'Movies', 'movie', ['/data/media/Movies'])]), 200)]);
    $operator = plexOperator();

    $slowAnswer = sessionApi($operator)->get('media-shares/plex/'.$slow->slug)->assertOk();
    $goodAnswer = sessionApi($operator)->get('media-shares/plex/'.$good->slug)->assertOk();

    expect($slowAnswer->json('error'))->toBe('timeout')
        ->and($slowAnswer->json('libraries'))->toBe([])
        ->and($goodAnswer->json('error'))->toBeNull()
        ->and($goodAnswer->json('libraries'))->toHaveCount(1);
});

it('answers reauth_required for a 401', function () {
    Http::fake(['*' => Http::response('SERVER-WORDS', 401)]);
    $plex = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-main', 'base_url' => 'http://plex-main.example.invalid:32400']);

    $answer = sessionApi(plexOperator())->get('media-shares/plex/'.$plex->slug)->assertOk();

    expect($answer->json('error'))->toBe('reauth_required')
        ->and($answer->getContent())->not->toContain('SERVER-WORDS');
});

it('never returns the plex token or the server error text', function () {
    Http::fake(['*' => plexTimeout()]);
    $plex = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-main', 'base_url' => 'http://plex-main.example.invalid:32400']);
    $operator = plexOperator();

    $answer = sessionApi($operator)->get('media-shares/plex/'.$plex->slug);
    $check = sessionApi($operator)->post('media-shares/plex/'.$plex->slug.'/check', ['rows' => [['plex_path' => '/a', 'local_path' => '/srv/none', 'name' => 'x']]]);

    foreach ([$answer->getContent(), $check->getContent()] as $content) {
        expect($content)->not->toContain(CONNECTION_KEY_MARKER)->not->toContain('secret-host');
    }
    expect(json_encode(AuditEntry::query()->get()->toArray()))->not->toContain(CONNECTION_KEY_MARKER);
});

it('lets shares.manage read proposals without connections.view', function () {
    $plex = plexServerWith([plexLibrary('1', 'Movies', 'movie', ['/data/media/Movies'])]);
    $keeper = userWithPermissions(['shares.manage']);

    sessionApi($keeper)->get('media-shares/plex/'.$plex->slug)->assertOk();
});

it('answers 403 for proposals, check, create and remove without shares.manage', function () {
    $plex = plexServerWith([]);
    $pair = PlexImportPrefix::query()->create(['connection_id' => $plex->id, 'plex_prefix' => '/a', 'local_prefix' => '/b']);
    $viewer = userWithPermissions(['catalog.browse', 'connections.view', 'grants.manage']);
    $api = sessionApi($viewer);
    $slug = 'media-shares/plex/'.$plex->slug;

    $api->get($slug)->assertForbidden();
    $api->post($slug.'/check', ['rows' => [['plex_path' => '/a']]])->assertForbidden();
    $api->post($slug.'/import', ['rows' => []])->assertForbidden();
    $api->delete($slug.'/prefixes/'.$pair->id)->assertForbidden();
    expect(PlexImportPrefix::query()->count())->toBe(1);
});

it('answers 404 for a connection that is not a plex server', function () {
    $sonarr = connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-main']);

    sessionApi(plexOperator())->get('media-shares/plex/'.$sonarr->slug)->assertNotFound();
});

it('does not count an unselected row as a duplicate of a selected one', function () {
    $folder = mediaShareRoot('Movies');
    $plex = plexServerWith([]);

    $rows = sessionApi(plexOperator())->post('media-shares/plex/'.$plex->slug.'/check', ['rows' => [
        ['plex_path' => '/a', 'local_path' => $folder, 'name' => 'Same', 'selected' => true],
        ['plex_path' => '/b', 'local_path' => $folder, 'name' => 'Same', 'selected' => false],
    ]])->assertOk()->json('rows');

    expect(array_column($rows, 'state'))->toBe(['readable', 'readable'])
        ->and(array_column($rows, 'name_state'))->toBe(['ok', 'ok']);
});

it('offers the same pair again while the draft already holds it, so the page settles', function () {
    $folder = mediaShareRoot('Movies');
    $plex = plexServerWith([]);
    $row = ['plex_path' => '/data/media/Movies', 'local_path' => $folder, 'name' => 'Movies'];

    $first = sessionApi(plexOperator())->post('media-shares/plex/'.$plex->slug.'/check', ['rows' => [$row]])->assertOk()->json('rows.0.pair');
    $again = sessionApi(plexOperator())->post('media-shares/plex/'.$plex->slug.'/check', ['rows' => [$row], 'draft' => [$first]])->assertOk()->json('rows.0.pair');

    expect($first)->not->toBeNull()->and($again)->toBe($first);
});
