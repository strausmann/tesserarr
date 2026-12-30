<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Execution\PathOutsideShare;
use App\Indexing\FolderScanner;
use App\Indexing\IndexRunner;
use App\Indexing\IndexScanFailed;
use App\Indexing\ScanMode;
use App\MediaShares\AllowedRoots;
use App\MediaShares\ForbiddenRoots;
use App\MediaShares\MediaShareRootRules;
use App\Models\User;
use App\Satellites\SatelliteRegistrar;
use Illuminate\Support\Facades\DB;

/*
| What a scan may read and how much it may write: the folder rules are asked
| again before every scan, a folder that leads elsewhere is left out, and the
| index of a share has a ceiling.
*/

it('asks the folder rules again before a scan, at the resolved path', function (string $broken, string $reason) {
    $root = indexTree(['media/' => ['a/' => []], 'other/' => []]);
    $share = indexShare("{$root}/media");
    app(IndexRunner::class)->run($share, ScanMode::Full);

    if ($broken === 'outside') {
        config()->set('tesserarr.share_roots', "{$root}/other");
    } else {
        // The folder was swapped for a link into a system folder after the share was made.
        rename("{$root}/media", "{$root}/media.old");
        symlink('/etc', "{$root}/media");
    }

    expect(fn () => app(IndexRunner::class)->run($share, ScanMode::Full))
        ->toThrow(IndexScanFailed::class, $reason);
    expect(indexedPaths($share->id))->toBe(['', 'a'])
        ->and($share->fresh()->index_status)->toBe('failed');
})->with([['outside', 'outside_allowed_roots'], ['link', 'forbidden_root']]);

it('leaves out a folder below the root that has become a link to another folder of the share', function () {
    $root = indexTree(['a/' => ['inside/' => []], 'b/' => []]);
    $scanner = new FolderScanner;
    $seen = [];
    foreach ($scanner->scan($root, '', ScanMode::Full) as $entry) {
        $seen[] = $entry->path;
        // "b" was listed as a folder; before it is walked it becomes a link to "a".
        if ($entry->path === 'a/inside') {
            rmdir("{$root}/b");
            symlink("{$root}/a", "{$root}/b");
        }
    }

    expect($seen)->toBe(['a/inside', 'a', '']);
});

it('stops a scan of a share on this server that has more folders than the index takes', function () {
    config()->set('tesserarr.index.max_entries', 3);
    $share = indexShare(indexTree(['a/' => [], 'b/' => [], 'c/' => []]));

    expect(fn () => app(IndexRunner::class)->run($share, ScanMode::Full))->toThrow(IndexScanFailed::class, 'too_many_entries');
    expect($share->fresh()->index_status)->toBe('failed');
});

it('does not read a root that cannot be resolved, also when it appears as a link right after', function () {
    $root = indexTree(['other/' => ['secret/' => []]]);
    $share = indexShare("{$root}/media");
    // The rules find no folder; it appears as a link before the scanner would read the stored path.
    app()->instance(MediaShareRootRules::class, new class(app(ForbiddenRoots::class), app(AllowedRoots::class)) extends MediaShareRootRules
    {
        public function resolve(string $path): ?string
        {
            symlink(dirname($path).'/other', $path);

            return null;
        }
    });

    expect(fn () => app(IndexRunner::class)->run($share, ScanMode::Full))->toThrow(PathOutsideShare::class);
    expect(indexedPaths($share->id))->toBe([])
        ->and($share->fresh()->index_status)->toBe('failed');
});

it('keeps the stored index under the ceiling over scans of parts, and a failed one costs no entry and no rule', function () {
    config()->set('tesserarr.index.max_entries', 4);
    $root = indexTree(['a/' => ['old/' => []], 'b/' => []]);
    $share = indexShare($root);
    app(IndexRunner::class)->run($share, ScanMode::Full);
    $grant = grantOn($share, User::factory()->create(), 'a/old')->id;

    // Three folders in the scan of "a", five in the index of the share after it.
    rmdir("{$root}/a/old");
    mkdir("{$root}/a/new1");
    mkdir("{$root}/a/new2");

    expect(fn () => app(IndexRunner::class)->run($share, ScanMode::Full, 'a'))->toThrow(IndexScanFailed::class, 'too_many_entries');
    expect(indexedPaths($share->id))->toBe(['', 'a', 'a/old', 'b'])
        ->and(DB::table('grants')->where('id', $grant)->value('orphaned_at'))->toBeNull();
});

it('takes a share with exactly as many folders as the ceiling', function () {
    config()->set('tesserarr.index.max_entries', 3);
    $share = indexShare(indexTree(['a/' => [], 'b/' => []]));

    expect(app(IndexRunner::class)->run($share, ScanMode::Full)->upserted)->toBe(3);
});

it('refuses batches of a satellite that would grow the index of a share past its ceiling', function () {
    config()->set('tesserarr.index.max_entries', 2);
    $ctx = claimedIndexJob();

    // Twice the ceiling while the scan runs: folders that were renamed are there until the final batch.
    postBatch($ctx, 1, [wireEntry('a'), wireEntry('b'), wireEntry('c'), wireEntry('d')])->assertNoContent();
    postBatch($ctx, 2, [wireEntry('e')])->assertStatus(422)->assertJson(['message' => 'too_many_entries']);
    postBatch($ctx, 2, [], final: true)->assertStatus(422)->assertJson(['message' => 'too_many_entries']);

    expect(indexedPaths($ctx['share']->id))->toBe(['a', 'b', 'c', 'd']);
});

/** How often the folders of a share are counted while $work runs. */
function countsOfTheIndex(Closure $work): int
{
    $counts = 0;
    DB::listen(function ($query) use (&$counts): void {
        if (str_starts_with($query->sql, 'select count(*)') && str_contains($query->sql, 'from "folder_index"')) {
            $counts++;
        }
    });
    $work();

    return $counts;
}

it('counts the index of a share once in a scan of several batches, not once a batch', function () {
    $folders = [];
    foreach (range(1, 2 * IndexRunner::BATCH_SIZE + 1) as $i) {
        $folders[sprintf('d%04d/', $i)] = [];
    }
    $share = indexShare(indexTree($folders));
    app(IndexRunner::class)->run($share, ScanMode::Full);

    expect(countsOfTheIndex(fn () => app(IndexRunner::class)->run($share, ScanMode::Full)))->toBe(1);
});

it('counts the index once over the batches of a satellite, and again only near the ceiling', function () {
    config()->set('tesserarr.index.max_entries', 3);
    $ctx = claimedIndexJob();

    // Twice the ceiling is 6 while the scan runs: two batches fit the bound, the third makes it count.
    expect(countsOfTheIndex(function () use ($ctx): void {
        postBatch($ctx, 1, [wireEntry('a'), wireEntry('b')])->assertNoContent();
        postBatch($ctx, 2, [wireEntry('c'), wireEntry('d')])->assertNoContent();
    }))->toBe(1)
        ->and(countsOfTheIndex(fn () => postBatch($ctx, 3, [wireEntry('e'), wireEntry('f'), wireEntry('g')])->assertStatus(422)))->toBe(1);
});

it('refuses a batch number no scan reaches', function () {
    $ctx = claimedIndexJob();

    postBatch($ctx, 10_001, [])->assertStatus(422)->assertJsonValidationErrors('batch_no');
});

it('locks the satellite before its job, in the order a revocation takes them', function () {
    $ctx = claimedIndexJob();
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (str_contains($query->sql, 'for update')) {
            $locks[] = str_contains($query->sql, 'from "satellite_jobs"') ? 'job' : (str_contains($query->sql, 'from "satellites"') ? 'satellite' : 'other');
        }
    });

    postBatch($ctx, 1, [wireEntry('a')])->assertNoContent();

    expect($locks)->toBe(['satellite', 'job']);
});

it('does not keep the root names of a satellite that hold control or direction characters', function () {
    $issued = app(SatelliteRegistrar::class)->register(Actor::cli('test'), 'Named NAS');

    $this->withToken($issued->plainTextToken)->postJson('/api/v1/satellite/heartbeat', [
        'protocol' => 1, 'version' => '0.1.0', 'capabilities' => [],
        'roots' => ['tv', "a\u{202E}b", "a\nb", "a\u{0007}", "a\u{200B}", 'Filme & Serien'],
        'active_job_ids' => [], 'finished_job_ids' => [],
    ])->assertNoContent();

    expect($issued->satellite->fresh()->roots)->toBe(['tv', 'Filme & Serien']);
});
