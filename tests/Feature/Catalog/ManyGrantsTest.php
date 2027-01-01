<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\VisibleGrants;
use App\Catalog\CatalogSearch;
use App\Catalog\FolderSearch;
use App\Catalog\FriendShareSummary;
use App\Catalog\Grant;
use App\Catalog\LevelBrowser;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
| Accounts with many rules (one per season folder is ordinary): the number of queries and of bound parameters stays
| the same, and no query walks one set of folders once for each row of another. Nothing here measures time.
*/

/** A share of 100 series with $seasons seasons each, and a rule of $friend on the first $rules season folders. */
function shareWithRules(User $friend, int $rules, int $seasons = 100): MediaShare
{
    $share = indexedShare([], 'Many');
    $row = fn (string $path, ?string $parent, string $name, int $depth) => [
        'media_share_id' => $share->id, 'path' => $path, 'parent_path' => $parent, 'name' => $name, 'depth' => $depth,
        'entry_count' => 0, 'child_folder_count' => 0, 'size_bytes' => 10, 'sort_key' => strtolower($name),
        'mtime' => now(), 'first_seen_at' => now(), 'scanned_at' => now(),
    ];
    $folders = [];
    $grants = [];
    foreach (range(0, 99) as $series) {
        $parent = sprintf('Series %03d', $series);
        $folders[] = $row($parent, '', $parent, 1);
        foreach (range(0, $seasons - 1) as $season) {
            $name = sprintf('Season %03d', $season);
            $folders[] = $row("{$parent}/{$name}", $parent, $name, 2);
        }
    }
    foreach (range(0, $rules - 1) as $i) {
        $grants[] = [
            'media_share_id' => $share->id, 'user_id' => $friend->id, 'created_at' => now(), 'updated_at' => now(),
            'relative_path' => sprintf('Series %03d/Season %03d', $i % 100, intdiv($i, 100)),
        ];
    }
    foreach (array_chunk($folders, 1000) as $chunk) {
        DB::table('folder_index')->insert($chunk);
    }
    foreach (array_chunk($grants, 1000) as $chunk) {
        DB::table('grants')->insert($chunk);
    }
    DB::statement('analyze folder_index');
    DB::statement('analyze grants');

    return $share;
}

/** @return list<QueryExecuted> the queries $work runs */
function queriesOf(Closure $work): array
{
    $queries = [];
    $listening = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$listening): void {
        if ($listening) {
            $queries[] = $query;
        }
    });
    $work();
    $listening = false;

    return $queries;
}

/**
 * The nodes of a plan, each with whether it runs once for every row of another: it is part of a sub-plan, or of the
 * inner side of a nested loop. What a hash or a materialisation holds is read once.
 *
 * @param  array<string, mixed>  $node
 */
function planNodes(array $node, bool $repeated = false): Generator
{
    yield [$node, $repeated];
    foreach ($node['Plans'] ?? [] as $child) {
        $inner = $node['Node Type'] === 'Nested Loop' && ($child['Parent Relationship'] ?? null) === 'Inner';
        $once = in_array($node['Node Type'], ['Hash', 'Materialize'], true) || ($child['Parent Relationship'] ?? null) === 'InitPlan';
        yield from planNodes($child, ! $once && ($repeated || $inner || ($child['Parent Relationship'] ?? null) === 'SubPlan'));
    }
}

/** Fails when the plan of a query reads the result of a named subquery once per row. */
function expectNoRepeatedScans(QueryExecuted $query): void
{
    if (! str_starts_with($query->sql, 'select') && ! str_starts_with($query->sql, 'with')) {
        return;
    }
    $plan = DB::selectOne('explain (format json) '.$query->sql, $query->bindings);
    $plan = json_decode((string) array_values((array) $plan)[0], true)[0]['Plan'];
    foreach (planNodes($plan) as [$node, $repeated]) {
        expect($node['Node Type'] === 'CTE Scan' && $repeated)->toBeFalse($query->sql);
    }
}

dataset('rule counts', [500, 10_000]);

it('answers a friend with many rules with the same few queries and parameters', function (int $rules) {
    $friend = asSession(catalogFriend());
    $share = shareWithRules($friend, $rules);
    $summary = app(FriendShareSummary::class);
    $level = app(LevelBrowser::class);
    $search = app(CatalogSearch::class);
    $work = [
        'summary' => fn () => $summary->for($friend),
        'top level' => fn () => $level->page($friend, $share, '', null),
        'one series' => fn () => $level->page($friend, $share, 'Series 007', null, 50, 'size'),
        'search' => fn () => $search->search($friend, 'Season 001'),
    ];

    $queries = array_map(fn (Closure $run) => queriesOf($run), $work);
    DB::table('grants')->where('relative_path', '<>', 'Series 007/Season 000')->delete();
    $withOne = array_map(fn (Closure $run) => count(queriesOf($run)), $work);

    foreach ($queries as $name => $run) {
        expect(count($run))->toBeLessThanOrEqual($withOne[$name] + 4, $name);
        foreach ($run as $query) {
            expect(count($query->bindings))->toBeLessThanOrEqual(60, $name.': '.$query->sql);
        }
    }
    DB::table('grants')->delete();
})->with('rule counts');

it('reads no set of folders once per row', function (int $rules) {
    $friend = asSession(catalogFriend());
    $share = shareWithRules($friend, $rules);
    $queries = [
        ...queriesOf(fn () => app(FriendShareSummary::class)->for($friend)),
        ...queriesOf(fn () => app(LevelBrowser::class)->page($friend, $share, '', null)),
    ];

    foreach ($queries as $query) {
        expectNoRepeatedScans($query);
    }
    // The figures themselves: a hundred rules to a series, each on an empty season folder.
    [$row] = app(FriendShareSummary::class)->for($friend);
    expect([$row->folderCount, $row->totalSizeBytes])->toBe([0, $rules * 10]);
})->with('rule counts');

it('keeps the pages of the rule keepers to a few queries as well', function (int $rules) {
    $friend = catalogFriend();
    $share = shareWithRules($friend, $rules);
    $keeper = asSession(userWithPermissions(['catalog.browse', 'grants.manage']));

    // The rules read into memory: those on a level and above it, not all of the share.
    $read = 0;
    Grant::retrieved(function () use (&$read): void {
        $read++;
    });

    $queries = [
        'level with rules' => queriesOf(fn () => app(LevelBrowser::class)->page($keeper, $share, '', null, 50, withRules: true)),
        'folder search' => queriesOf(fn () => app(FolderSearch::class)->search($keeper, $share, 'Season 001')),
        'account page' => queriesOf(fn () => app(VisibleGrants::class)->of($friend)),
    ];

    // A season of each series is found by the folder search (a hundred rules), and the account page lists a hundred.
    expect($read)->toBeLessThanOrEqual(300);
    foreach ($queries as $name => $run) {
        expect(count($run))->toBeLessThanOrEqual(15, $name);
        foreach ($run as $query) {
            expect(count($query->bindings))->toBeLessThanOrEqual(60, $name.': '.$query->sql);
        }
    }
})->with('rule counts');
