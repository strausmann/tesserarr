<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Catalog\FolderSearch;
use App\Catalog\SearchNotAllowed;
use App\Indexing\FolderIndex;
use App\Indexing\IndexRunner;
use App\Indexing\InvalidIndexEntry;
use App\Indexing\RescanFolder;
use App\Indexing\ScanMode;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/*
| The level browser and the search (task 21): one level of a share from the
| folder index, page by page, through the grant gate. Every request is the
| session API the page uses (/api/v1/app/catalog/...).
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
});

/** @return list<string> */
function numbered(int $count, string $prefix = 'Title '): array
{
    return array_map(fn (int $i) => $prefix.str_pad((string) $i, 4, '0', STR_PAD_LEFT), range(1, $count));
}

it('pages a folder with 3,000 children in pages of 50 with a stable cursor', function () {
    $share = indexedShare(numbered(3000));

    $first = getLevel($this->operator, $share)->assertOk();
    expect($first->json('total'))->toBe(3000)
        ->and($first->json('entries'))->toHaveCount(50)
        ->and($first->json('previous_cursor'))->toBeNull();

    // A folder that sorts before the pages read so far arrives meanwhile.
    indexFolders($share, ['Aaa Early']);

    $seen = levelNames($first);
    $cursor = $first->json('next_cursor');
    $pages = 1;
    while ($cursor !== null) {
        $page = getLevel($this->operator, $share, ['cursor' => $cursor])->assertOk();
        $seen = [...$seen, ...levelNames($page)];
        $cursor = $page->json('next_cursor');
        $pages++;
    }

    // 60 pages, every title once and in order: the new folder did not shift anything.
    expect($pages)->toBe(60)
        ->and($seen)->toBe(numbered(3000))
        ->and(count(array_unique($seen)))->toBe(3000);
});

it('goes back with the previous cursor to the rows above', function () {
    $share = indexedShare(numbered(120));

    $second = getLevel($this->operator, $share, ['cursor' => getLevel($this->operator, $share)->json('next_cursor')])->assertOk();
    $back = getLevel($this->operator, $share, ['cursor' => $second->json('previous_cursor')])->assertOk();

    expect(levelNames($second)[0])->toBe('Title 0051')
        ->and(levelNames($back))->toBe(numbered(50))
        ->and($back->json('previous_cursor'))->toBeNull()
        ->and($back->json('next_cursor'))->not->toBeNull();
});

it('refuses a cursor that is garbage or belongs to another sort order', function () {
    $share = indexedShare(numbered(120));
    $byName = getLevel($this->operator, $share)->json('next_cursor');

    getLevel($this->operator, $share, ['cursor' => '!!not a cursor'])->assertStatus(422)->assertJsonPath('error', 'invalid_cursor');
    getLevel($this->operator, $share, ['cursor' => $byName, 'sort' => 'size'])->assertStatus(422)->assertJsonPath('error', 'invalid_cursor');
});

it('shows a friend with a grant on 1 of 3,000 children total=1 and a full first page', function () {
    $share = indexedShare(numbered(3000));
    $friend = catalogFriend();
    grantOn($share, $friend, 'Title 2999');

    $one = getLevel($friend, $share)->assertOk();
    expect($one->json('total'))->toBe(1)
        ->and(levelNames($one))->toBe(['Title 2999'])
        ->and($one->json('next_cursor'))->toBeNull();

    // 120 grants scattered over the level: the first page is full, not what is left of a page of 50.
    $other = catalogFriend();
    foreach (range(20, 2999, 25) as $i) {
        grantOn($share, $other, 'Title '.str_pad((string) $i, 4, '0', STR_PAD_LEFT));
    }
    $many = getLevel($other, $share)->assertOk();
    expect($many->json('total'))->toBe(120)
        ->and($many->json('entries'))->toHaveCount(50)
        ->and($many->json('next_cursor'))->not->toBeNull();
});

it('shows no size or counts for a path-only ancestor of a granted subtree', function () {
    $share = indexedShare(['Serien/Alpha/Staffel 1', 'Serien/Beta', 'Filme']);
    setFolderValues($share, ['Serien' => [9_000, 1_700_000_000], 'Serien/Alpha' => [5_000, 1_700_000_000], 'Serien/Alpha/Staffel 1' => [4_000, 1_700_000_000]]);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien/Alpha/Staffel 1');

    $root = getLevel($friend, $share)->assertOk()->json('entries');
    $alpha = getLevel($friend, $share, ['path' => 'Serien/Alpha'])->assertOk()->json('entries');

    expect($root)->toHaveCount(1)
        ->and($root[0])->toMatchArray(['name' => 'Serien', 'visibility' => 'path', 'size_bytes' => null, 'entry_count' => null, 'child_folder_count' => null, 'mtime' => null])
        ->and($alpha[0])->toMatchArray(['name' => 'Staffel 1', 'visibility' => 'full', 'size_bytes' => 4000])
        ->and(getLevel($friend, $share, ['path' => 'Serien'])->json('entries.0.name'))->toBe('Alpha');
    // Siblings of the way are not listed, and neither is a folder outside every grant.
    expect(levelNames(getLevel($friend, $share, ['path' => 'Serien'])))->toBe(['Alpha']);
    getLevel($friend, $share, ['path' => 'Filme'])->assertForbidden();
    getLevel($friend, $share, ['path' => 'Serien/Beta'])->assertForbidden();
});

it('answers a folder that does not exist like one that is hidden', function () {
    $share = indexedShare(['Serien/Alpha', 'Geheim']);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');

    $hidden = getLevel($friend, $share, ['path' => 'Geheim'])->assertForbidden();
    $missing = getLevel($friend, $share, ['path' => 'Gibtsnicht'])->assertForbidden();

    expect($missing->json())->toBe($hidden->json());
});

it('refuses a path with a parent step before it reads anything', function () {
    $share = indexedShare(['Serien/Alpha', 'Geheim']);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');

    getLevel($friend, $share, ['path' => 'Serien/../Geheim'])->assertStatus(422)->assertJsonPath('error', 'invalid_path');
    getLevel($this->operator, $share, ['path' => '/Serien'])->assertStatus(422)->assertJsonPath('error', 'invalid_path');
});

it('offers only letters that exist in the visible level in the A–Z bar and jumps to the first page of a letter', function () {
    $share = indexedShare(['Abend', 'Atlas', 'Brücke', 'Der Glasbläser', 'Zorro', '12 Years']);

    $level = getLevel($this->operator, $share)->assertOk();
    expect($level->json('letters'))->toBe(['#', 'A', 'B', 'G', 'Z']);

    $g = getLevel($this->operator, $share, ['starts_with' => 'g'])->assertOk();
    expect(levelNames($g))->toBe(['Der Glasbläser', 'Zorro'])
        ->and($g->json('previous_cursor'))->not->toBeNull();

    // A friend sees the letters of what is granted, not of what exists.
    $friend = catalogFriend();
    grantOn($share, $friend, 'Zorro');
    expect(getLevel($friend, $share)->json('letters'))->toBe(['Z']);
});

it('jumps to a letter beyond the first page by loading from the server, not by scrolling the loaded window', function () {
    // 412 titles, 400 of them before the W.
    $names = [...array_map(fn (string $n) => 'A'.$n, array_map(fn (int $i) => str_pad((string) $i, 3, '0', STR_PAD_LEFT), range(1, 400))), 'Wald', 'Weizen', 'Windstille', 'Zeit', 'Zorro', 'Zug', 'Zwei', 'Zebra', 'Zimt', 'Zirkus', 'Zoo', 'Zukunft'];
    $share = indexedShare($names);

    DB::enableQueryLog();
    $jump = getLevel($this->operator, $share, ['starts_with' => 'w'])->assertOk();
    $queries = count(DB::getQueryLog());

    expect($jump->json('total'))->toBe(412)
        ->and(levelNames($jump)[0])->toBe('Wald')
        ->and($jump->json('entries'))->toHaveCount(12)
        ->and($jump->json('previous_cursor'))->not->toBeNull()
        ->and($queries)->toBeLessThan(20);

    // "Vorherige laden" continues upwards from the jump.
    $above = getLevel($this->operator, $share, ['cursor' => $jump->json('previous_cursor')])->assertOk();
    expect($above->json('entries'))->toHaveCount(50)->and(levelNames($above)[49])->toBe('A400');
});

it('groups digits and other characters under # and sorts them first', function () {
    $share = indexedShare(['Abend', '12 Years', '(Cover)', '日本', 'Zorro']);

    $all = getLevel($this->operator, $share)->assertOk();
    expect($all->json('letters'))->toBe(['#', 'A', 'Z'])
        ->and(levelNames($all))->toBe(['(Cover)', '12 Years', '日本', 'Abend', 'Zorro'])
        ->and(levelNames(getLevel($this->operator, $share, ['starts_with' => '#'])))->toBe(['(Cover)', '12 Years', '日本', 'Abend', 'Zorro']);
});

it('sorts by the key without the leading article', function () {
    $share = indexedShare(['Der Glasbläser', 'Fuchs im Schnee', 'Ärger', 'Atlas']);

    expect(levelNames(getLevel($this->operator, $share)))->toBe(['Ärger', 'Atlas', 'Fuchs im Schnee', 'Der Glasbläser']);
});

it('filters a level by name fragment and sorts by size and mtime', function () {
    $share = indexedShare(['Alabama', 'Alaska', 'Bern', 'Chalet', 'Paris_100%']);
    setFolderValues($share, [
        'Alabama' => [100, 1_700_000_300], 'Alaska' => [900, 1_700_000_100], 'Bern' => [500, 1_700_000_500],
        'Chalet' => [300, 1_700_000_200], 'Paris_100%' => [700, 1_700_000_400],
    ]);

    $filtered = getLevel($this->operator, $share, ['filter' => 'ALA'])->assertOk();
    expect(levelNames($filtered))->toBe(['Alabama', 'Alaska'])->and($filtered->json('total'))->toBe(2);
    // The wildcard characters of LIKE are plain characters in a filter.
    expect(levelNames(getLevel($this->operator, $share, ['filter' => '100%'])))->toBe(['Paris_100%'])
        ->and(levelNames(getLevel($this->operator, $share, ['filter' => '%'])))->toBe(['Paris_100%']);

    expect(levelNames(getLevel($this->operator, $share, ['sort' => 'size'])))->toBe(['Alaska', 'Paris_100%', 'Bern', 'Chalet', 'Alabama'])
        ->and(levelNames(getLevel($this->operator, $share, ['sort' => 'mtime'])))->toBe(['Bern', 'Paris_100%', 'Alabama', 'Chalet', 'Alaska']);

    // A page of the size order continues where it ended, ties by name.
    $page = getLevel($this->operator, $share, ['sort' => 'size', 'per_page' => 2])->assertOk();
    $next = getLevel($this->operator, $share, ['sort' => 'size', 'per_page' => 2, 'cursor' => $page->json('next_cursor')])->assertOk();
    expect(levelNames($page))->toBe(['Alaska', 'Paris_100%'])->and(levelNames($next))->toBe(['Bern', 'Chalet']);
});

it('shows an operator the state of the rules on each folder and a friend none', function () {
    $share = indexedShare(['Serien/Alpha', 'Serien/Beta', 'Filme/Kino', 'Musik']);
    $sam = User::factory()->withRole('user')->create(['username' => 'sam']);
    $kim = User::factory()->withRole('user')->create(['username' => 'kim']);
    grantOn($share, null, 'Musik');
    grantOn($share, $sam, 'Serien');
    grantOn($share, $kim, 'Serien');
    grantOn($share, $sam, 'Filme/Kino');

    $rules = collect(getLevel($this->operator, $share)->assertOk()->json('entries'))->mapWithKeys(fn ($e) => [$e['name'] => $e['rule']]);
    expect($rules['Musik'])->toBe(['state' => 'all', 'users' => []])
        ->and($rules['Serien'])->toBe(['state' => 'users', 'users' => ['kim', 'sam']])
        ->and($rules['Filme'])->toBe(['state' => 'partial', 'users' => []]);

    $inner = collect(getLevel($this->operator, $share, ['path' => 'Serien'])->json('entries'))->mapWithKeys(fn ($e) => [$e['name'] => $e['rule']]);
    // The rules on the folder above count for what is inside it.
    expect($inner['Alpha'])->toBe(['state' => 'users', 'users' => ['kim', 'sam']]);

    expect(getLevel($sam, $share)->json('entries.0.rule'))->toBeNull();
});

it('finds folders across the whole share for an operator and hides them for a friend', function () {
    $share = indexedShare(['Serien/Alpha/Staffel 1', 'Filme/Alphabet', 'Musik']);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');

    $found = $this->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')
        ->getJson('/api/v1/app/shares/'.$share->id.'/folders/search?q=alpha')->assertOk();
    expect(array_column($found->json('hits'), 'path'))->toBe(['Filme/Alphabet', 'Serien/Alpha'])
        ->and($found->json('hits.0'))->toHaveKeys(['path', 'name', 'size_bytes', 'rule']);

    $this->actingAs($friend)->withHeader('X-Requested-With', 'tesserarr')
        ->getJson('/api/v1/app/shares/'.$share->id.'/folders/search?q=alpha')->assertForbidden();
    // Not through the class either: a friend finds nothing of the share this way.
    expect(fn () => app(FolderSearch::class)->search(asSession($friend), $share, 'alpha'))->toThrow(SearchNotAllowed::class);
});

it('refuses a search fragment that is too short', function () {
    $share = indexedShare(['Alpha']);

    $this->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')
        ->getJson('/api/v1/app/shares/'.$share->id.'/folders/search?q=al')->assertStatus(422)->assertJsonPath('error', 'fragment_too_short');
});

it('treats the characters of a search as text', function () {
    $share = indexedShare(['100% Natur', 'Alpha']);

    $found = $this->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')
        ->getJson('/api/v1/app/shares/'.$share->id.'/folders/search?q='.urlencode('100%'))->assertOk();

    expect(array_column($found->json('hits'), 'path'))->toBe(['100% Natur']);
});

it('lists the media shares an account sees on the catalogue page', function () {
    $visible = indexedShare(['Serien'], 'Visible');
    $hidden = indexedShare(['Filme'], 'Hidden');
    $friend = catalogFriend();
    grantOn($visible, $friend, 'Serien');

    $page = $this->actingAs($friend)->get('/catalog')->assertOk();
    $names = collect($page->inertiaProps('shares'))->pluck('name')->all();

    expect($names)->toBe(['Visible'])
        ->and(collect($this->actingAs($this->operator)->get('/catalog')->inertiaProps('shares'))->pluck('name')->all())->toBe(['Hidden', 'Visible']);
});

function rescanRequest(User $by, MediaShare $share, string $path)
{
    return test()->actingAs($by)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/shares/'.$share->id.'/rescan', ['path' => $path]);
}

it('queues a reread of one folder and answers at once', function () {
    Queue::fake();
    $share = indexedShare(['Serien/Alpha']);

    rescanRequest($this->operator, $share, 'Serien/Alpha')->assertStatus(202)->assertJsonPath('queued', true);

    Queue::assertPushed(RescanFolder::class, fn (RescanFolder $job) => $job->shareId === $share->id && $job->path === 'Serien/Alpha');
    expect(AuditEntry::query()->where('action', 'media_share.reindex')->count())->toBe(1);
});

it('lets the job update the subtree and the sizes of its ancestors', function () {
    $root = indexTree(['Serien' => ['Alpha' => ['a.mkv' => str_repeat('x', 100)], 'Beta' => ['b.mkv' => str_repeat('x', 50)]]]);
    ageFolders($root);
    $share = indexShare($root);
    app(IndexRunner::class)->run($share, ScanMode::Full);
    expect((int) FolderIndex::query()->where('media_share_id', $share->id)->where('path', '')->value('size_bytes'))->toBe(150);
    file_put_contents($root.'/Serien/Alpha/new.mkv', str_repeat('y', 400));
    mkdir($root.'/Serien/Alpha/Extras');

    (new RescanFolder($share->id, 'Serien/Alpha'))->handle(app(IndexRunner::class));

    $sizes = FolderIndex::query()->where('media_share_id', $share->id)->pluck('size_bytes', 'path')->map(fn ($s) => (int) $s)->all();
    expect($sizes['Serien/Alpha'])->toBe(500)->and($sizes['Serien'])->toBe(550)->and($sizes[''])->toBe(550)->and($sizes['Serien/Beta'])->toBe(50)
        ->and($sizes)->toHaveKey('Serien/Alpha/Extras')
        ->and(Cache::has(RescanFolder::lockKey($share->id)))->toBeFalse();
});

it('refuses to reread a folder with a path that is not clean without queueing a job', function () {
    Queue::fake();
    $share = indexedShare(['Serien/Alpha']);

    foreach (['Serien/../Alpha', '/Serien', 'Serien/', 'Serien//Alpha', 'Serien/.'] as $path) {
        rescanRequest($this->operator, $share, $path)->assertStatus(422)->assertJsonPath('error', 'invalid_path');
    }
    rescanRequest($this->operator, $share, 'Serien/Gibtsnicht')->assertStatus(422)->assertJsonPath('error', 'unknown_path');

    Queue::assertNothingPushed();
    expect(Cache::has(RescanFolder::lockKey($share->id)))->toBeFalse();
});

it('checks the path again in the job and gives the share back', function () {
    $share = indexedShare(['Serien']);
    Cache::put(RescanFolder::lockKey($share->id), true, 60);

    expect(fn () => (new RescanFolder($share->id, 'Serien/../Serien'))->handle(app(IndexRunner::class)))->toThrow(InvalidIndexEntry::class)
        ->and(Cache::has(RescanFolder::lockKey($share->id)))->toBeFalse();
});

it('says a scan runs already when a second one is asked for during the first', function () {
    Queue::fake();
    $share = indexedShare(['Serien']);

    rescanRequest($this->operator, $share, 'Serien')->assertStatus(202);
    rescanRequest($this->operator, $share, 'Serien')->assertStatus(409)->assertJsonPath('error', 'scan_running');
    Queue::assertPushed(RescanFolder::class, 1);

    // A scan that died long ago does not hold the share: the runner takes it over, so the button must not refuse.
    Cache::forget(RescanFolder::lockKey($share->id));
    DB::table('media_shares')->where('id', $share->id)->update(['index_status' => 'scanning', 'index_started_at' => now()->subSeconds(IndexRunner::STALE_AFTER_SECONDS + 60)]);
    Queue::fake();
    rescanRequest($this->operator, $share, 'Serien')->assertStatus(202);
    Queue::assertPushed(RescanFolder::class, 1);
    Cache::forget(RescanFolder::lockKey($share->id));

    // A scan of the share by anything else counts as well.
    Cache::forget(RescanFolder::lockKey($share->id));
    DB::table('media_shares')->where('id', $share->id)->update(['index_status' => 'scanning', 'index_started_at' => now()]);
    rescanRequest($this->operator, $share, 'Serien')->assertStatus(409)->assertJsonPath('error', 'scan_running');
    Queue::assertPushed(RescanFolder::class, 1);
});

it('lets only grants.manage reread a folder or search a share', function () {
    $share = indexedShare(['Serien']);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');

    $this->actingAs($friend)->withHeader('X-Requested-With', 'tesserarr')
        ->postJson('/api/v1/app/shares/'.$share->id.'/rescan', ['path' => 'Serien'])->assertForbidden();
});

it('shows the Plex libraries only to an account that sees everything', function () {
    $friend = catalogFriend();
    $viewer = userWithPermissions(['catalog.browse', 'catalog.view_all']);

    $this->actingAs($friend)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/plex-libraries')->assertForbidden();
    $this->actingAs($viewer)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/plex-libraries')->assertOk()->assertJsonPath('servers', []);
});

it('lists shares and levels to a token with catalog.browse and nothing to one without', function () {
    $share = indexedShare(['Serien', 'Filme']);
    $friend = catalogFriend();
    grantOn($share, $friend, 'Serien');
    $token = $friend->createToken('arr', ['catalog.browse'])->plainTextToken;

    $this->withToken($token)->getJson('/api/v1/catalog/shares')->assertOk()->assertJsonPath('shares.0.name', 'Series');
    $level = $this->withToken($token)->getJson('/api/v1/catalog/shares/'.$share->id.'/level')->assertOk();
    expect(levelNames($level))->toBe(['Serien']);
    $this->withToken($token)->getJson('/api/v1/catalog/shares/'.$share->id.'/level?path=Filme')->assertForbidden();

    // The next request is another sign-in: the guard of this test run remembers the first token.
    auth()->forgetGuards();
    $bare = $friend->createToken('none', ['tokens.manage_own'])->plainTextToken;
    $this->withToken($bare)->getJson('/api/v1/catalog/shares')->assertForbidden();
});

it('answers the root of a share the account sees nothing of like a share that does not exist', function () {
    $friend = catalogFriend();
    $share = indexedShare(['Serien/Alpha']);

    getLevel($friend, $share)->assertForbidden()->assertJsonPath('error', 'forbidden');
    $missing = getLevel($friend, (new MediaShare)->forceFill(['id' => 999999]))->json();
    expect(getLevel($friend, $share)->json())->toBe($missing);

    grantOn($share, $friend, 'Serien/Alpha');
    getLevel($friend, $share)->assertOk();
});

it('answers the root of a share the owner of a token sees nothing of with a 403, too', function () {
    $friend = catalogFriend();
    $share = indexedShare(['Serien/Alpha']);
    $token = $friend->createToken('t', ['catalog.browse'])->plainTextToken;

    test()->withToken($token)->getJson('/api/v1/catalog/shares/'.$share->id.'/level')->assertForbidden();
});

it('still shows the root of a share that is not read yet to an account that sees everything', function () {
    $share = indexShare(mediaShareRoot(), 'Unread');

    getLevel($this->operator, $share)->assertOk()->assertJsonPath('total', 0);
});

it('keeps the size and the time of a folder that is shown by name only out of the order and the cursors', function (string $sort) {
    $friend = catalogFriend();
    $share = indexedShare(['A/x', 'B/y', 'C/z']);
    setFolderValues($share, [
        'A' => [5_000_111, 1_700_000_111], 'B' => [9_000_222, 1_700_000_222], 'C' => [1_000_333, 1_700_000_333],
        'A/x' => [10, 1_700_000_001], 'B/y' => [20, 1_700_000_002], 'C/z' => [30, 1_700_000_003],
    ]);
    foreach (['A/x', 'B/y', 'C/z'] as $path) {
        grantOn($share, $friend, $path);
    }

    $first = getLevel($friend, $share, ['sort' => $sort, 'per_page' => 1])->assertOk();
    $cursor = (string) $first->json('next_cursor');
    $decoded = base64_decode(strtr($cursor, '-_', '+/'));

    // The three top folders are by name only: their order is the order of names, whatever they weigh.
    expect($first->json('entries.0.name'))->toBe('A')
        ->and($decoded)->not->toContain('5000111')->not->toContain('9000222')->not->toContain('1000333')
        ->not->toContain('1700000111')->not->toContain('1700000222')->not->toContain('1700000333');

    $second = getLevel($friend, $share, ['sort' => $sort, 'per_page' => 1, 'cursor' => $cursor])->assertOk();
    expect($second->json('entries.0.name'))->toBe('B');
})->with(['size', 'mtime']);

it('keeps a job reserved for longer than the longest rescan may run', function () {
    $longest = (new RescanFolder(1, ''))->timeout;

    expect((int) config('queue.connections.database.retry_after'))->toBeGreaterThan($longest)
        ->and((int) config('queue.connections.redis.retry_after'))->toBeGreaterThan($longest);
});
