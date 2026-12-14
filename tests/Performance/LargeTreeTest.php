<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\Indexing\FolderScanner;
use App\Indexing\FragmentTooShort;
use App\Indexing\IndexRunner;
use App\Indexing\KnownTree;
use App\Indexing\ScanMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
| The folder index on a synthetic tree (task 18a, group "performance", an own
| CI job): one folder with 3,000 subfolders, 5,200 folders in all, three small
| files in each. It checks that the index is complete and that the indexes of
| the table CAN serve the two queries of the level browser and the search (the
| plans are read with seqscan off, because on a small table the planner is
| right to prefer a scan; the question is whether the index could serve). It
| measures times but does not gate on them: a time limit is a number of this
| machine. Set INDEX_PERF_REPORT to a file to get the measurements as JSON.
*/

const SYNTHETIC_FOLDERS = 5_200;

/** The tree: root, "wide" with 3,000 children, "other" with 33 branches of 65 leaves and 20 more leaves. */
function syntheticTree(): string
{
    static $root = null;
    if ($root !== null) {
        return $root;
    }

    $root = mediaShareRoot();
    $folders = [];
    $make = function (string $path) use ($root, &$folders): void {
        mkdir("{$root}/{$path}", 0o755, true);
        foreach (['a.mkv', 'b.srt', 'c.nfo'] as $i => $file) {
            file_put_contents("{$root}/{$path}/{$file}", str_repeat('x', 100 * ($i + 1)));
        }
        $folders[] = "{$root}/{$path}";
    };

    $make('wide');
    foreach (range(1, 3000) as $i) {
        // Some of the names hold a fragment to search for.
        $make(sprintf($i % 150 === 0 ? 'wide/Season %04d xyz-special' : 'wide/Season %04d', $i));
    }
    $make('other');
    foreach (range(1, 33) as $b) {
        $make(sprintf('other/branch%02d', $b));
        foreach (range(1, 65) as $leaf) {
            $make(sprintf('other/branch%02d/leaf%02d', $b, $leaf));
        }
    }
    foreach (range(1, 20) as $leaf) {
        $make(sprintf('other/extra%02d', $leaf));
    }

    // Folders were created inside folders: their mtimes are "now". Age them all, so an unchanged folder is trusted.
    $old = time() - 3600;
    foreach (array_reverse($folders) as $folder) {
        touch($folder, $old);
    }
    touch($root, $old);

    return $root;
}

/**
 * The plan of $query with sequential scans switched off, so the question is
 * whether an index COULD serve it. $drop (statements that remove other indexes)
 * run first, inside a transaction that is rolled back afterwards: the planner may prefer another
 * index of the same table (the one on the share), and an index it does not
 * choose is not proof that the one under test could not serve.
 *
 * @param  list<string>  $drop  e.g. 'drop index <name>'
 */
function explainWithoutSeqScan(Builder $query, array $drop = []): string
{
    $plan = '';
    DB::beginTransaction();
    try {
        foreach ($drop as $statement) {
            DB::statement($statement);
        }
        DB::statement('analyze folder_index');
        DB::statement('set local enable_seqscan = off');
        $plan = implode("\n", array_map(fn ($row) => $row->{'QUERY PLAN'}, DB::select('explain '.$query->toSql(), $query->getBindings())));
    } finally {
        // Drops the dropped indexes again and ends the SET LOCAL.
        DB::rollBack();
    }

    return $plan;
}

/** @param array<string, mixed> $values */
function recordMeasurement(array $values): void
{
    $file = getenv('INDEX_PERF_REPORT');
    if (is_string($file) && $file !== '') {
        file_put_contents($file, json_encode($values)."\n", FILE_APPEND);
    }
}

beforeEach(function () {
    $this->root = syntheticTree();
    $this->share = indexShare($this->root, 'Synthetic');
});

it('indexes the synthetic tree completely', function () {
    $started = hrtime(true);
    $delta = app(IndexRunner::class)->run($this->share, ScanMode::Full);
    $seconds = (hrtime(true) - $started) / 1e9;

    expect(FolderIndex::query()->count())->toBe(SYNTHETIC_FOLDERS + 1)   // including the root
        ->and($delta->upserted)->toBe(SYNTHETIC_FOLDERS + 1)
        // 3 files of 100 + 200 + 300 bytes in each of the 5,200 folders.
        ->and((int) FolderIndex::query()->where('path', '')->value('size_bytes'))->toBe(SYNTHETIC_FOLDERS * 600)
        ->and(FolderIndex::query()->where('path', 'wide')->value('child_folder_count'))->toBe(3000);

    recordMeasurement(['full_scan_s' => round($seconds, 3), 'folders' => SYNTHETIC_FOLDERS + 1]);
})->group('performance');

it('re-indexes the unchanged synthetic tree incrementally with far fewer readdir calls', function () {
    $runner = app(IndexRunner::class);
    $started = hrtime(true);
    $runner->run($this->share, ScanMode::Full);
    $fullSeconds = (hrtime(true) - $started) / 1e9;

    // The counters belong to a scanner: count the same walks with one of their own.
    $full = new FolderScanner;
    foreach ($full->scan($this->root, '', ScanMode::Full) as $entry) {
        // read through
    }
    $fullReaddirCalls = $full->readdirCalls();

    $known = new KnownTree;
    foreach (FolderIndex::query()->where('media_share_id', $this->share->id)->get() as $row) {
        $known->add(new FolderIndexEntry($row->path, $row->entry_count, $row->child_folder_count, $row->size_bytes, $row->mtime->getTimestamp()), $row->scanned_at->getTimestamp());
    }
    $incremental = new FolderScanner;
    $count = 0;
    foreach ($incremental->scan($this->root, '', ScanMode::Incremental, $known) as $entry) {
        $count++;
    }
    $incrementalReaddirCalls = $incremental->readdirCalls();

    $started = hrtime(true);
    $runner->run($this->share, ScanMode::Incremental);
    $incrementalSeconds = (hrtime(true) - $started) / 1e9;

    expect($fullReaddirCalls)->toBe(SYNTHETIC_FOLDERS + 1)
        ->and($count)->toBe(SYNTHETIC_FOLDERS + 1)
        ->and($incrementalReaddirCalls)->toBeLessThan($fullReaddirCalls / 10)
        // Every known folder is still checked with a stat.
        ->and($incremental->statCalls())->toBe(SYNTHETIC_FOLDERS + 1)
        ->and(FolderIndex::query()->count())->toBe(SYNTHETIC_FOLDERS + 1);

    recordMeasurement([
        'full_scan_with_write_s' => round($fullSeconds, 3),
        'incremental_scan_with_write_s' => round($incrementalSeconds, 3),
        'readdir_full' => $fullReaddirCalls,
        'readdir_incremental' => $incrementalReaddirCalls,
    ]);
})->group('performance');

// P9: these check that the index is USABLE (ANALYZE and seqscan off), not the planner's choice on a small table.
it('can serve one page of the 3,000-child folder from the composite index', function () {
    app(IndexRunner::class)->run($this->share, ScanMode::Full);

    $page = FolderIndex::childrenPage($this->share->id, 'wide', 'Season 1500', 100);
    $plan = explainWithoutSeqScan($page);

    expect($plan)->toContain('Index Scan')->toContain('folder_index_children_index')->not->toContain('Seq Scan')
        ->and($page->get())->toHaveCount(100)
        ->and($page->get()->first()->name)->toBeGreaterThan('Season 1500');

    $started = hrtime(true);
    $page->get();
    recordMeasurement(['page_query_ms' => round((hrtime(true) - $started) / 1e6, 2)]);
})->group('performance');

it('can find a folder by a name fragment of at least 3 characters through the trigram index', function () {
    app(IndexRunner::class)->run($this->share, ScanMode::Full);

    $search = FolderIndex::nameContains($this->share->id, 'xyz');
    // Both B-tree indexes that start with the share can serve the share filter, and on a small table the planner may
    // prefer one of them. Drop them inside the rolled-back transaction: what is left is the trigram index or a scan,
    // and scans are off, so a plan without the trigram index means it cannot serve.
    $plan = explainWithoutSeqScan($search, ['drop index folder_index_children_index', 'alter table folder_index drop constraint folder_index_share_path_unique']);

    expect($plan)->toContain('Bitmap Index Scan')->toContain('folder_index_name_trgm')->not->toContain('Seq Scan')
        ->and($search->get())->toHaveCount(20)
        // Without regard to case, and a LIKE wildcard in the fragment is a plain character.
        ->and(FolderIndex::nameContains($this->share->id, 'XYZ-SPECIAL')->get())->toHaveCount(20)
        ->and(FolderIndex::nameContains($this->share->id, '%%%')->get())->toHaveCount(0);

    $started = hrtime(true);
    $search->get();
    recordMeasurement(['search_query_ms' => round((hrtime(true) - $started) / 1e6, 2)]);
})->group('performance');

it('rejects search fragments shorter than 3 characters', function (string $fragment) {
    expect(fn () => FolderIndex::nameContains(1, $fragment))->toThrow(FragmentTooShort::class);
})->with(['empty' => [''], 'one' => ['a'], 'two' => ['xy'], 'two and blanks' => [' xy '], 'two multibyte' => ['äö']])->group('performance');
