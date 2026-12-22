<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditEntry;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\MediaShares\AllowedRoots;
use App\MediaShares\ContentKind;
use App\MediaShares\ForbiddenRoots;
use App\MediaShares\MediaShare;
use App\MediaShares\MediaShareRootRules;
use App\MediaShares\Plex\ImportRejected;
use App\MediaShares\Plex\ImportRow;
use App\MediaShares\Plex\PlexImportPrefix;
use App\MediaShares\Plex\PlexPathTranslator;
use App\MediaShares\Plex\PlexShareImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
| Creating the ticked rows (task 22b): all or none in one transaction, every row checked again by the server,
| the origin of the share kept, the pairs remembered only when asked, nothing of a path in the log.
*/

/** @return array{section_key: string, plex_path: string, local_path: string, name: string, kind: string} */
function importRowOf(string $name, ?string $local = null, string $plexPath = '/data/media/Movies', string $key = '1', string $kind = 'movies'): array
{
    return ['section_key' => $key, 'plex_path' => $plexPath, 'local_path' => $local ?? mediaShareRoot(), 'name' => $name, 'kind' => $kind];
}

function importUrl(string $slug = 'plex-main'): string
{
    return 'media-shares/plex/'.$slug.'/import';
}

it('creates all selected shares in one transaction with an audit entry each', function () {
    $plex = plexServerWith(plexLibraryKeys());
    $one = mediaShareRoot('Movies');
    $two = mediaShareRoot('Shows');

    $answer = sessionApi(plexOperator())->post(importUrl(), ['rows' => [
        importRowOf('Movies', $one, '/data/media/Movies', '1', 'movies'),
        importRowOf('Shows', $two, '/data/media/Shows', '2', 'series'),
    ]])->assertCreated();

    expect($answer->json('created'))->toBe(2)
        ->and(MediaShare::query()->orderBy('id')->pluck('root_path')->all())->toBe([$one, $two])
        ->and(MediaShare::query()->orderBy('id')->pluck('content_kind')->map(fn ($kind) => $kind->value)->all())->toBe(['movies', 'series']);
    $entries = AuditEntry::query()->where('action', 'media_share.create')->orderBy('id')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries[0]->context)->toMatchArray(['share' => 'Movies', 'site' => 'central', 'source' => 'plex', 'connection' => $plex->slug])
        // The path never goes into the log: the entry names the share and the connection.
        ->and(json_encode($entries->toArray()))->not->toContain($one)->not->toContain('/data/media');
});

it('creates nothing when one row is invalid and reports the row', function () {
    plexServerWith(plexLibraryKeys());

    $answer = sessionApi(plexOperator())->post(importUrl(), ['rows' => [
        importRowOf('Fine', mediaShareRoot('Fine')),
        importRowOf('Broken', '/srv/does-not-exist-22b'),
    ]])->assertStatus(422);

    expect($answer->json('error'))->toBe('selection_refused')
        ->and($answer->json('rows'))->toHaveKey('1')->not->toHaveKey('0')
        ->and($answer->json('rows.1.state'))->toBe('unreadable')
        ->and(MediaShare::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'media_share.create')->count())->toBe(0);
});

it('re-validates every row on create and ignores a stale readable result', function () {
    $plex = plexServerWith(plexLibraryKeys());
    $operator = plexOperator();
    $folder = mediaShareRoot('Movies');
    $checked = sessionApi($operator)->post('media-shares/plex/'.$plex->slug.'/check', ['rows' => [['plex_path' => '/a', 'local_path' => $folder, 'name' => 'Movies']]]);
    expect($checked->json('rows.0.state'))->toBe('readable');

    // The check was green, then the folder became a system folder: the server does not look at what the page saw.
    $answer = sessionApi($operator)->post(importUrl(), ['rows' => [importRowOf('Movies', '/etc')]])->assertStatus(422);

    expect($answer->json('rows.0.state'))->toBe('forbidden_root')
        ->and(MediaShare::query()->count())->toBe(0);
});

it('applies the forbidden roots again on create even when the check said readable', function (string $path) {
    plexServerWith(plexLibraryKeys());

    $answer = sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('System', $path)]])->assertStatus(422);

    expect($answer->json('rows.0.state'))->toBe('forbidden_root')
        ->and(MediaShare::query()->count())->toBe(0);
})->with(['/', '/etc', '/usr/share', '/var', '/proc']);

it('refuses the application, storage and backup folders on create', function () {
    plexServerWith(plexLibraryKeys());

    foreach ([base_path(), storage_path('app'), database_path()] as $path) {
        $answer = sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('Tesserarr', $path)]])->assertStatus(422);
        expect($answer->json('rows.0.state'))->toBe('forbidden_root');
    }
    expect(MediaShare::query()->count())->toBe(0);
});

it('refuses a row outside the configured allowed roots on create', function () {
    plexServerWith(plexLibraryKeys());
    config(['tesserarr.share_roots' => '/srv/allowed-only']);

    $answer = sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('Elsewhere')]])->assertStatus(422);

    expect($answer->json('rows.0.state'))->toBe('outside_allowed_roots');
});

it('creates a row inside the configured allowed roots', function () {
    plexServerWith(plexLibraryKeys());
    $folder = mediaShareRoot('Movies');
    config(['tesserarr.share_roots' => dirname($folder)]);

    sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('Movies', $folder)]])->assertCreated();

    expect(MediaShare::query()->count())->toBe(1);
});

it('refuses a taken name, a duplicate name, a duplicate folder and an address-like name, each with its own state', function () {
    plexServerWith(plexLibraryKeys());
    MediaShare::query()->create(['name' => 'Taken', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    $same = mediaShareRoot('Same');
    $link = dirname($same).'/same-link';
    symlink($same, $link);

    $answer = sessionApi(plexOperator())->post(importUrl(), ['rows' => [
        importRowOf('taken', mediaShareRoot('A')),
        importRowOf('Twin', mediaShareRoot('B')),
        importRowOf('twin', mediaShareRoot('C')),
        importRowOf('Dir one', $same),
        importRowOf('Dir two', $link),
        importRowOf('alice@example.org', mediaShareRoot('D')),
    ]])->assertStatus(422);

    expect(array_column($answer->json('rows'), 'name_state'))->toBe(['taken', 'duplicate_in_request', 'duplicate_in_request', 'ok', 'ok', 'invalid'])
        ->and($answer->json('rows.3.state'))->toBe('duplicate_in_request')
        ->and($answer->json('rows.4.state'))->toBe('duplicate_in_request')
        ->and(MediaShare::query()->count())->toBe(1);
});

it('refuses more than 50 rows', function () {
    plexServerWith(plexLibraryKeys());
    $rows = array_map(fn (int $n) => importRowOf('Library '.$n, mediaShareRoot('r'.$n)), range(1, 51));

    sessionApi(plexOperator())->post(importUrl(), ['rows' => $rows])->assertStatus(422)->assertJsonValidationErrors('rows');

    expect(MediaShare::query()->count())->toBe(0);
});

it('accepts 50 worst-case rows within the body limit', function () {
    plexServerWith(array_map(fn (int $n) => plexLibrary((string) $n, 'Library '.$n, 'movie', ['/data/media/'.$n]), range(1, 50)));
    // Two paths of about 4000 bytes in each of 50 rows: the biggest honest request the page can send.
    $deep = mediaShareRoot();
    for ($i = 0; $i < 15; $i++) {
        $deep .= '/'.str_repeat(chr(97 + $i), 250);
    }
    mkdir($deep, 0o755, true);
    $plexPath = '/data/'.str_repeat('p', 3990);
    $rows = [];
    for ($n = 1; $n <= 50; $n++) {
        $leaf = $deep.'/r'.$n;
        mkdir($leaf);
        $rows[] = importRowOf('Worst case '.$n, $leaf, $plexPath, (string) $n);
    }
    $body = json_encode(['rows' => $rows], JSON_THROW_ON_ERROR);

    expect(strlen($body))->toBeGreaterThan(380_000)->toBeLessThan(524_288);
    sessionApi(plexOperator())->post(importUrl(), ['rows' => $rows])->assertCreated();

    expect(MediaShare::query()->count())->toBe(50);
});

it('stores the plex connection and section key on the created share and on no manual share', function () {
    $plex = plexServerWith(plexLibraryKeys());
    $operator = plexOperator();
    sessionApi($operator)->post(importUrl(), ['rows' => [importRowOf('Movies', mediaShareRoot('Movies'), '/data/media/Movies', '3')]])->assertCreated();
    test()->actingAs($operator)->post('/media-shares', ['name' => 'By hand', 'site_type' => 'central', 'root_path' => mediaShareRoot('Hand')]);

    $imported = MediaShare::query()->where('name', 'Movies')->sole();
    $manual = MediaShare::query()->where('name', 'By hand')->sole();

    expect($imported->plex_connection_id)->toBe($plex->id)
        ->and($imported->plex_section_key)->toBe('3')
        ->and($manual->plex_connection_id)->toBeNull()
        ->and($manual->plex_section_key)->toBeNull();
});

it('does not let the manual form set the origin of a share', function () {
    $plex = plexServerWith(plexLibraryKeys());

    test()->actingAs(plexOperator())->post('/media-shares', [
        'name' => 'Forged', 'site_type' => 'central', 'root_path' => mediaShareRoot('Forged'),
        'plex_connection_id' => $plex->id, 'plex_section_key' => '1',
    ]);

    expect(MediaShare::query()->where('name', 'Forged')->sole()->plex_connection_id)->toBeNull();
});

it('writes no path mapping on the share', function () {
    plexServerWith(plexLibraryKeys());
    sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('Movies', mediaShareRoot('Movies'))], 'remember' => true])->assertCreated();

    expect(DB::table('media_shares')->whereNotNull('path_mappings')->count())->toBe(0);
});

it('keeps the imported shares and clears the origin when the connection is deleted', function () {
    $plex = plexServerWith(plexLibraryKeys());
    $operator = plexOperator();
    sessionApi($operator)->post(importUrl(), ['rows' => [importRowOf('Movies', mediaShareRoot('Movies'), '/data/media/Movies', '3')], 'remember' => true])->assertCreated();

    test()->actingAs($operator)->delete('/admin/connections/'.$plex->slug)->assertRedirect();

    $share = MediaShare::query()->sole();
    expect($share->plex_connection_id)->toBeNull()
        ->and($share->plex_section_key)->toBe('3')
        // The pairs go with the connection.
        ->and(PlexImportPrefix::query()->count())->toBe(0);
});

it('remembers a pair only when asked', function () {
    $plex = plexServerWith(plexLibraryKeys());
    $operator = plexOperator();
    $folder = mediaShareRoot('Movies');

    sessionApi($operator)->post(importUrl(), ['rows' => [importRowOf('Movies', $folder, '/data/media/Movies')]])->assertCreated();
    expect(PlexImportPrefix::query()->count())->toBe(0);

    sessionApi($operator)->post(importUrl(), ['rows' => [importRowOf('Movies two', mediaShareRoot('Movies'), '/data/media/Movies')], 'remember' => true])->assertCreated();

    $pair = PlexImportPrefix::query()->sole();
    expect($pair->connection_id)->toBe($plex->id)
        ->and($pair->plex_prefix)->toBe('/data/media')
        ->and($pair->local_prefix)->toBe(dirname(MediaShare::query()->where('name', 'Movies two')->sole()->root_path));
});

it('does not remember a pair that the stored pairs already give or that equals the path of plex', function () {
    $plex = plexServerWith(plexLibraryKeys());
    $local = mappedFolder($plex->id, 'Movies');
    $same = mediaShareRoot('Same');

    sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('Movies', $local, '/data/media/Movies'), importRowOf('Same', $same, $same, '2')], 'remember' => true])->assertCreated();

    expect(PlexImportPrefix::query()->count())->toBe(1);
});

it('refuses a 33rd stored pair', function () {
    $plex = plexServerWith(plexLibraryKeys());
    foreach (range(1, PlexPathTranslator::MAX_PAIRS) as $n) {
        PlexImportPrefix::query()->create(['connection_id' => $plex->id, 'plex_prefix' => '/p'.$n, 'local_prefix' => '/l'.$n]);
    }

    $answer = sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('Movies', mediaShareRoot('Movies'), '/data/media/Movies')], 'remember' => true])->assertStatus(422);

    expect($answer->json('reason'))->toBe('prefix_limit')
        ->and(MediaShare::query()->count())->toBe(0)
        ->and(PlexImportPrefix::query()->count())->toBe(PlexPathTranslator::MAX_PAIRS);
});

it('removes a stored pair', function () {
    $plex = plexServerWith(plexLibraryKeys());
    $keep = PlexImportPrefix::query()->create(['connection_id' => $plex->id, 'plex_prefix' => '/keep', 'local_prefix' => '/k']);
    $drop = PlexImportPrefix::query()->create(['connection_id' => $plex->id, 'plex_prefix' => '/drop', 'local_prefix' => '/d']);
    $other = connectionOf(ConnectionKind::Plex);
    $foreign = PlexImportPrefix::query()->create(['connection_id' => $other->id, 'plex_prefix' => '/foreign', 'local_prefix' => '/f']);
    $api = sessionApi(plexOperator());

    // A pair of another connection is not reachable through this one.
    $api->delete('media-shares/plex/'.$plex->slug.'/prefixes/'.$foreign->id)->assertNotFound();
    $answer = $api->delete('media-shares/plex/'.$plex->slug.'/prefixes/'.$drop->id)->assertOk();

    expect(array_column($answer->json('prefixes'), 'id'))->toBe([$keep->id])
        ->and(PlexImportPrefix::query()->count())->toBe(2);
});

it('audits set and remove with the connection slug and the count and no path', function () {
    $plex = plexServerWith(plexLibraryKeys());
    $operator = plexOperator();
    $folder = mediaShareRoot('me@example.org');
    sessionApi($operator)->post(importUrl(), ['rows' => [importRowOf('Movies', $folder, '/data/media/Movies')], 'remember' => true])->assertCreated();
    $pair = PlexImportPrefix::query()->sole();
    sessionApi($operator)->delete('media-shares/plex/'.$plex->slug.'/prefixes/'.$pair->id)->assertOk();

    $set = AuditEntry::query()->where('action', 'plex_import_prefix.set')->sole();
    $removed = AuditEntry::query()->where('action', 'plex_import_prefix.remove')->sole();

    expect($set->context)->toEqual(['connection' => $plex->slug, 'count' => 1])
        ->and($removed->context)->toEqual(['connection' => $plex->slug, 'count' => 0])
        // A folder name with "@" in it did not stop the entry, and it is in no entry.
        ->and(json_encode(AuditEntry::query()->get()->toArray()))->not->toContain('me@example.org');
});

it('creates a share for a folder whose name contains an at sign', function () {
    plexServerWith(plexLibraryKeys());
    $folder = mediaShareRoot('me@example.org');

    sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('Movies', $folder)]])->assertCreated();

    expect(MediaShare::query()->sole()->root_path)->toBe($folder);
});

it('returns the validated return path in the import answer', function () {
    plexServerWith(plexLibraryKeys());

    $answer = sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('Movies')], 'return' => '/first-run'])->assertCreated();

    expect($answer->json('redirect'))->toBe('/first-run');
});

it('returns no redirect for return=//evil.example, an absolute url or a backslash path', function (string $return) {
    plexServerWith(plexLibraryKeys());

    $answer = sessionApi(plexOperator())->post(importUrl(), ['rows' => [importRowOf('Movies', mediaShareRoot('M'.md5($return)))], 'return' => $return])->assertCreated();

    expect($answer->json('redirect'))->toBeNull();
})->with(['//evil.example', 'https://evil.example/', '/\\evil.example', '/%2F%2Fevil', "/first-run\n//evil"]);

it('leaves the manual form working when plex is down', function () {
    $plex = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-main', 'base_url' => 'http://plex-main.example.invalid:32400']);
    Http::fake(['*' => plexTimeout()]);
    $operator = plexOperator();

    sessionApi($operator)->get('media-shares/plex/'.$plex->slug)->assertOk()->assertJsonPath('error', 'timeout');
    test()->actingAs($operator)->post('/media-shares', ['name' => 'By hand', 'site_type' => 'central', 'root_path' => mediaShareRoot('Hand')])->assertRedirect('/media-shares');

    expect(MediaShare::query()->where('name', 'By hand')->exists())->toBeTrue();
});

it('shows the new page with the plex servers and a way back', function () {
    plexServerWith(plexLibraryKeys());

    $page = test()->actingAs(plexOperator())->get('/media-shares/new?return=/first-run');

    expect($page->inertiaProps('connections'))->toBe([['id' => Connection::query()->sole()->id, 'slug' => 'plex-main', 'name' => 'Plex Main']])
        ->and($page->inertiaProps('return'))->toBe('/first-run');
    test()->actingAs(plexOperator())->get('/media-shares/new?return=//evil.example')->assertOk();
    expect(test()->actingAs(plexOperator())->get('/media-shares/new?return=//evil.example')->inertiaProps('return'))->toBeNull();
});

it('answers 403 on the new page without shares.manage', function () {
    test()->actingAs(userWithPermissions(['catalog.browse']))->get('/media-shares/new')->assertForbidden();
});

it('holds the value that is stored against the closed folders, also when the folder changes after the check', function () {
    $good = mediaShareRoot();
    $bad = '/etc/ssh';
    // The folder resolves to a safe path for the check and to a closed one for the second look, as a swapped link would.
    $calls = 0;
    app()->extend(MediaShareRootRules::class, function () use (&$calls, $good, $bad) {
        return new class($good, $bad, $calls) extends MediaShareRootRules
        {
            public function __construct(private readonly string $good, private readonly string $bad, private int &$calls)
            {
                parent::__construct(app(ForbiddenRoots::class), app(AllowedRoots::class));
            }

            public function resolve(string $root): ?string
            {
                return ++$this->calls <= 1 ? $this->good : $this->bad;
            }
        };
    });
    $connection = plexServerWith(plexSections([plexLibrary('1', 'TV', 'show', ['/data/media/tv'])]));

    expect(fn () => app(PlexShareImporter::class)->import(
        Actor::cli('test'),
        $connection,
        [new ImportRow('1', '/data/media/tv', $good, 'TV', ContentKind::Series)],
        false,
    ))->toThrow(ImportRejected::class)
        ->and(MediaShare::query()->count())->toBe(0);
});

it('keeps the spaces of a folder name when it checks and imports, and trims the share name', function () {
    $plex = plexServerWith(plexLibraryKeys());
    $padded = mediaShareRoot('Movies ');
    $plain = mediaShareRoot('Movies');
    $api = sessionApi(plexOperator());

    // Both folders exist; the one with the space is the one the row names.
    $checked = $api->post('media-shares/plex/'.$plex->slug.'/check', ['rows' => [['plex_path' => '/data/media/Movies ', 'local_path' => $padded, 'name' => 'Padded', 'selected' => true]]]);
    expect($checked->json('rows.0.local_path'))->toBe($padded);

    $api->post(importUrl($plex->slug), ['rows' => [importRowOf('  Padded  ', $padded, '/data/media/Movies ')]])->assertCreated();

    $share = MediaShare::query()->where('name', 'Padded')->firstOrFail();
    expect($share->root_path)->toBe($padded)->not->toBe($plain);
});

it('refuses a row whose library the server does not list and creates nothing', function () {
    $plex = plexServerWith(plexLibraryKeys());

    $answer = sessionApi(plexOperator())->post(importUrl($plex->slug), ['rows' => [importRowOf('One'), importRowOf('Ghost', null, '/data/media/Ghost', '99')]]);

    $answer->assertStatus(422)->assertJsonPath('reason', 'unknown_library');
    expect(MediaShare::query()->count())->toBe(0);
});

it('refuses the import when the server cannot confirm its libraries', function () {
    $plex = plexServerWith(plexLibraryKeys());
    Http::fake(['*' => plexTimeout()]);

    $answer = sessionApi(plexOperator())->post(importUrl($plex->slug), ['rows' => [importRowOf('One')]]);

    $answer->assertStatus(422)->assertJsonPath('reason', 'plex_unavailable');
    expect(MediaShare::query()->count())->toBe(0)
        ->and($answer->getContent())->not->toContain('secret-host');
});
