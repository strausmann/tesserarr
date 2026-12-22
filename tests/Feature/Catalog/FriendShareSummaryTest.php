<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Catalog\Grant;
use App\Catalog\ShareVisit;
use App\Http\Middleware\AddVersionHeader;
use App\Indexing\FolderIndex;
use App\MediaShares\ContentKind;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Tests\Support\Spies\GrantGateSpy;

/*
| The friend's view of the shares (task 21a, Friend-Home.dc.html "Deine
| Freigaben"): one row per share the account sees, with figures that are
| counted only on the folders the grant gate shows in full. A figure is a way
| to learn about folders, so every one of them is held to the gate: the tests
| below change what the account may NOT see and expect the row to stay as it is.
*/

beforeEach(function () {
    $this->friend = catalogFriend();
});

/** The rows of the page of the friend home, as the page gets them. */
function pageRows(User $user): array
{
    auth()->forgetGuards();

    return test()->actingAs($user)->get('/shared')->assertOk()->inertiaProps('shares');
}

/** The rows of the token path. */
function tokenRows(User $user, string $query = ''): array
{
    auth()->forgetGuards();

    return test()->withToken($user->createToken('t-'.bin2hex(random_bytes(3)), ['catalog.browse'])->plainTextToken)
        ->getJson('/api/v1/catalog/share-summary'.$query)->assertOk()->json();
}

/** The headers of a partial reload of the friend home that asks only for $prop. */
function partialHeaders(string $prop): array
{
    return ['X-Inertia' => 'true', 'X-Inertia-Version' => AddVersionHeader::build(), 'X-Inertia-Partial-Component' => 'friend/Home', 'X-Inertia-Partial-Data' => $prop];
}

function visitedAt(User $user, MediaShare $share, string $at): void
{
    DB::table('share_visits')->updateOrInsert(
        ['user_id' => $user->id, 'media_share_id' => $share->id],
        ['last_visited_at' => $at],
    );
}

function firstSeen(MediaShare $share, array $paths, string $at): void
{
    FolderIndex::query()->where('media_share_id', $share->id)->whereIn('path', $paths)->update(['first_seen_at' => $at]);
}

it('lists only shares visible through the grant gate', function () {
    $mine = indexedShare(['Serien/Alpha'], 'Mine');
    $other = indexedShare(['Filme/Beta'], 'Other');
    $none = indexedShare(['Musik/Gamma'], 'Nobody');
    grantOn($mine, $this->friend, 'Serien');
    grantOn($other, null, 'Filme');
    // A rule for somebody else shows the friend nothing.
    grantOn($none, catalogFriend(), 'Musik');

    expect(array_column(pageRows($this->friend), 'name'))->toBe(['Mine', 'Other'])
        ->and(array_column(tokenRows($this->friend)['shares'], 'name'))->toBe(['Mine', 'Other']);
});

it('labels the count as folders, not titles', function () {
    $share = indexedShare(['Serien/Alpha', 'Serien/Beta'], 'Series');
    grantOn($share, $this->friend, 'Serien');
    $row = pageRows($this->friend)[0];

    expect($row)->toHaveKey('folder_count')->not->toHaveKey('title_count')->not->toHaveKey('movie_count')
        ->and($row['folder_count'])->toBe(2);
    // Counting titles needs the Plex assignment (0.2.0): until then the interface says "folders".
    foreach (['en', 'de'] as $locale) {
        $words = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, 512, JSON_THROW_ON_ERROR);
        expect($words['shares.folders'])->toBe($locale === 'en' ? 'Folders' : 'Ordner')
            ->and(array_filter($words, fn ($v, $k) => str_starts_with($k, 'shares.') && preg_match('/\b(movies?|series|titles?|filme|serien|titel)\b/i', (string) $v) === 1 && ! str_starts_with($k, 'shares.kind.'), ARRAY_FILTER_USE_BOTH))->toBe([]);
    }
});

it('counts folders new since the last visit and resets after the visit', function () {
    $share = indexedShare(['Serien/Alpha', 'Serien/Beta', 'Serien/Gamma'], 'Series');
    grantOn($share, $this->friend, 'Serien');
    visitedAt($this->friend, $share, '2026-12-01 10:00:00+00');
    firstSeen($share, ['Serien/Alpha', 'Serien/Beta', 'Serien/Gamma'], '2026-11-01 10:00:00+00');
    firstSeen($share, ['Serien/Gamma'], '2026-12-05 10:00:00+00');

    $first = pageRows($this->friend)[0];
    $second = pageRows($this->friend)[0];

    expect($first['new_since_last_visit'])->toBe(1)
        ->and($second['new_since_last_visit'])->toBe(0)
        // The visit is the time of the request that showed the number.
        ->and(ShareVisit::query()->where('user_id', $this->friend->id)->firstOrFail()->last_visited_at->diffInSeconds(now(), true))->toBeLessThan(60);
});

it('counts nothing as new on the first visit and then records it', function () {
    $share = indexedShare(['Serien/Alpha'], 'Series');
    grantOn($share, $this->friend, 'Serien');

    expect(pageRows($this->friend)[0]['new_since_last_visit'])->toBe(0)
        ->and(ShareVisit::query()->where('user_id', $this->friend->id)->count())->toBe(1);
});

it('does not mark a visit when the page is searched or a tool reads the summary', function () {
    $share = indexedShare(['Serien/Alpha'], 'Series');
    grantOn($share, $this->friend, 'Serien');

    // A partial reload that asks for the search result alone does not make the figures, so it marks nothing.
    $this->actingAs($this->friend)->get('/shared', partialHeaders('matches'))->assertOk();
    expect(ShareVisit::query()->count())->toBe(0);

    // Nor does a tool: "new" is the person's own.
    auth()->forgetGuards();
    tokenRows($this->friend);
    expect(ShareVisit::query()->count())->toBe(0);
});

it('sums sizes and folder counts across rows', function () {
    $a = indexedShare(['Serien/Alpha', 'Serien/Beta'], 'A');
    $b = indexedShare(['Filme/Gamma'], 'B');
    grantOn($a, $this->friend, 'Serien');
    grantOn($b, $this->friend, 'Filme');
    setFolderValues($a, ['Serien' => [5000, 1_700_000_100]]);
    setFolderValues($b, ['Filme' => [700, 1_700_000_200]]);
    visitedAt($this->friend, $a, '2026-12-01 10:00:00+00');
    firstSeen($a, ['Serien/Alpha'], '2026-12-02 10:00:00+00');
    firstSeen($a, ['Serien/Beta'], '2026-11-01 10:00:00+00');

    $body = tokenRows($this->friend);

    expect(array_column($body['shares'], 'folder_count'))->toBe([2, 1])
        ->and(array_column($body['shares'], 'total_size_bytes'))->toBe([5000, 700])
        ->and($body['totals'])->toBe(['folder_count' => 3, 'total_size_bytes' => 5700, 'new_since_last_visit' => 1]);
});

it('counts only granted subtrees and never the rest of the share', function () {
    $share = indexedShare(['Serien/Alpha/S01', 'Serien/Beta', 'Filme/Geheim', 'Filme/Noch-geheimer', 'Serien2/Alpha'], 'Mixed');
    grantOn($share, $this->friend, 'Serien');
    setFolderValues($share, ['' => [999_999, 1_900_000_000], 'Serien' => [3000, 1_700_000_100], 'Filme' => [888_888, 1_900_000_000], 'Serien2' => [777_777, 1_900_000_000]]);

    $before = tokenRows($this->friend)['shares'][0];

    // What the account may not see changes: the row does not.
    setFolderValues($share, ['' => [1, 1_990_000_000], 'Filme' => [2, 1_990_000_000], 'Serien2' => [3, 1_990_000_000]]);
    FolderIndex::query()->where('media_share_id', $share->id)->where('path', 'like', 'Filme/%')->delete();
    $after = tokenRows($this->friend)['shares'][0];

    expect($before['folder_count'])->toBe(2)
        ->and($before['total_size_bytes'])->toBe(3000)
        ->and($before['last_changed_at'])->toBe(gmdate('Y-m-d\TH:i:sP', 1_700_000_100))
        ->and($after)->toBe($before);
});

it('counts folders that are only visible by name with size 0 and no time', function () {
    // The grant is deep down: "Serien" and "Serien/Alpha" lead to it and show by name only.
    $share = indexedShare(['Serien/Alpha/S01', 'Serien/Alpha/S02', 'Serien/Beta'], 'Deep');
    grantOn($share, $this->friend, 'Serien/Alpha/S01');
    setFolderValues($share, ['Serien' => [900_000, 1_990_000_000], 'Serien/Alpha' => [800_000, 1_990_000_000], 'Serien/Alpha/S01' => [40, 1_700_000_300], 'Serien/Alpha/S02' => [600_000, 1_990_000_000]]);

    $row = tokenRows($this->friend)['shares'][0];

    // S01 has no folders below it: the granted level is S01 itself, and what is on the way to it adds nothing.
    expect($row['total_size_bytes'])->toBe(40)
        ->and($row['last_changed_at'])->toBe(gmdate('Y-m-d\TH:i:sP', 1_700_000_300))
        ->and($row['folder_count'])->toBe(0);
});

it('does not count nested grants twice', function () {
    $share = indexedShare(['Serien/Alpha/S01', 'Serien/Alpha/S02', 'Serien/Beta'], 'Nested');
    setFolderValues($share, ['Serien' => [4000, 1_700_000_100], 'Serien/Alpha' => [3000, 1_700_000_100]]);
    $alone = tokenRows($this->friend);
    expect($alone['shares'])->toBe([]);

    grantOn($share, $this->friend, 'Serien');
    grantOn($share, $this->friend, 'Serien/Alpha');
    grantOn($share, null, 'Serien/Alpha/S01');
    $row = tokenRows($this->friend)['shares'][0];

    expect($row['folder_count'])->toBe(2)
        ->and($row['total_size_bytes'])->toBe(4000);
});

it('marks default grants as everyone and individual grants as only you', function () {
    $shared = indexedShare(['Filme/A'], 'For all');
    $private = indexedShare(['Filme/B'], 'Mine only');
    grantOn($shared, null, 'Filme');
    grantOn($private, $this->friend, 'Filme');

    $rows = collect(tokenRows($this->friend)['shares'])->pluck('scope', 'name')->all();

    expect($rows)->toBe(['For all' => 'everyone', 'Mine only' => 'only_you']);
});

it('shows quality as not yet available in 0.1.0', function () {
    $share = indexedShare(['Filme/A'], 'Films');
    grantOn($share, $this->friend, 'Filme');

    $row = pageRows($this->friend)[0];
    $words = json_decode((string) file_get_contents(lang_path('en.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($row)->toHaveKey('quality')
        ->and($row['quality'])->toBeNull()
        ->and($words['shares.quality.later'])->toBe('From the Plex assignment');
});

it('ignores a rule whose folder is gone', function () {
    $share = indexedShare(['Serien/Alpha', 'Filme/Beta'], 'Orphans');
    grantOn($share, $this->friend, 'Serien');
    $lost = grantOn($share, $this->friend, 'Filme');
    $lost->forceFill(['orphaned_at' => now()])->save();
    $kept = indexedShare(['Filme/Beta'], 'Only orphaned');
    grantOn($kept, $this->friend, 'Filme')->forceFill(['orphaned_at' => now()])->save();

    $rows = tokenRows($this->friend)['shares'];

    expect(array_column($rows, 'name'))->toBe(['Orphans'])
        ->and($rows[0]['folder_count'])->toBe(1);
});

it('enters the gate once for the list and once per share', function () {
    $a = indexedShare(['Serien/Alpha'], 'A');
    $b = indexedShare(['Filme/Beta'], 'B');
    indexedShare(['Musik/Gamma'], 'C');
    grantOn($a, $this->friend, 'Serien');
    grantOn($b, $this->friend, 'Filme');

    $page = GrantGateSpy::install();
    pageRows($this->friend);
    $token = GrantGateSpy::install();
    tokenRows($this->friend);

    // The list of shares once, then each share once: a figure never reaches the folders another way.
    expect($page->entriesFor(routeNamedSummary('friend.home')))->toBe(3)
        ->and($token->entriesFor(routeNamedSummary('api.catalog.share_summary')))->toBe(3);
});

function routeNamedSummary(string $name): Route
{
    return collect(Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->first(fn ($r) => $r->getName() === $name) ?? throw new RuntimeException("no route {$name}");
}

it('refuses a token without catalog.browse and an account without it', function () {
    $nobody = userWithPermissions([]);
    $token = $this->friend->createToken('t', ['status.view'])->plainTextToken;

    auth()->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/catalog/share-summary')->assertForbidden();
    auth()->forgetGuards();
    $this->actingAs($nobody)->get('/shared')->assertForbidden();
});

it('searches the names of shares and of the top level folders the account sees', function () {
    $series = indexedShare(['Serien/Dark', 'Serien/Dexter', 'Geheim/Dunkel'], 'Series');
    $music = indexedShare(['Musik/Jazz'], 'Music');
    grantOn($series, $this->friend, 'Serien');
    grantOn($music, $this->friend, 'Musik');

    $names = fn (string $q) => array_column(tokenRows($this->friend, '?q='.urlencode($q))['shares'], 'name');

    expect($names('dex'))->toBe(['Series'])
        ->and($names('MUS'))->toBe(['Music'])
        ->and($names('jazz'))->toBe(['Music'])
        // The folder the account cannot see does not answer the search.
        ->and($names('dunkel'))->toBe([])
        ->and($names('100%'))->toBe([])
        ->and($names(''))->toBe(['Music', 'Series']);
});

it('answers the page search with the ids of the matching shares and keeps the figures', function () {
    $series = indexedShare(['Serien/Dark'], 'Series');
    $music = indexedShare(['Musik/Jazz'], 'Music');
    grantOn($series, $this->friend, 'Serien');
    grantOn($music, $this->friend, 'Musik');

    $page = $this->actingAs($this->friend)->get('/shared?q=jazz', partialHeaders('matches'));

    expect($page->assertOk()->json('props.matches'))->toBe([$music->id])->and($page->json('props'))->not->toHaveKey('shares');
});

it('saves and validates the content kind of a share', function () {
    $operator = User::factory()->operator()->create();
    $root = mediaShareRoot();

    auth()->forgetGuards();
    $this->actingAs($operator)->post('/media-shares', ['name' => 'Music', 'site_type' => 'central', 'root_path' => $root, 'content_kind' => 'music'])->assertRedirect();
    $share = MediaShare::query()->where('name', 'Music')->firstOrFail();
    expect($share->content_kind)->toBe(ContentKind::Music);

    auth()->forgetGuards();
    $this->actingAs($operator)->put('/media-shares/'.$share->id, ['name' => 'Music', 'content_kind' => 'podcasts'])->assertSessionHasErrors('content_kind');
    auth()->forgetGuards();
    $this->actingAs($operator)->put('/media-shares/'.$share->id, ['name' => 'Music', 'content_kind' => 'series'])->assertRedirect();
    expect($share->fresh()->content_kind)->toBe(ContentKind::Series);

    auth()->forgetGuards();
    // One folder, one share (task 22b): the second share gets a folder of its own.
    $this->actingAs($operator)->post('/media-shares', ['name' => 'Plain', 'site_type' => 'central', 'root_path' => mediaShareRoot()])->assertRedirect();
    expect(MediaShare::query()->where('name', 'Plain')->firstOrFail()->content_kind)->toBe(ContentKind::Other);
});

it('shows the figures of one account without the rules of another', function () {
    $share = indexedShare(['Serien/Alpha', 'Serien/Beta'], 'Series');
    $other = catalogFriend();
    grantOn($share, $this->friend, 'Serien/Alpha');
    grantOn($share, $other, 'Serien/Beta');
    setFolderValues($share, ['Serien/Alpha' => [10, 1_700_000_000], 'Serien/Beta' => [20, 1_700_000_000]]);

    expect(tokenRows($this->friend)['shares'][0]['total_size_bytes'])->toBe(10)
        ->and(tokenRows($other)['shares'][0]['total_size_bytes'])->toBe(20)
        ->and(Grant::query()->count())->toBe(2);
});
