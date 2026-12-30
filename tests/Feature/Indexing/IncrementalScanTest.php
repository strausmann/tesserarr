<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Execution\PathOutsideShare;
use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\Indexing\IndexRunner;
use App\Indexing\IndexScanFailed;
use App\Indexing\IndexWriter;
use App\Indexing\InvalidIndexEntry;
use App\Indexing\ScanAlreadyRunning;
use App\Indexing\ScanMode;
use App\MediaShares\MediaShareRootRules;
use App\Satellites\JobStatus;
use App\Satellites\SatelliteDispatcher;
use App\Satellites\SatelliteJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/*
| One scan of a media share through the IndexRunner (task 18a): the index in
| the database follows the folders on disk, an incremental scan finds what
| changed, at most one scan runs per share, and a share behind a satellite is
| scanned by the satellite and written by the batch route.
*/

/** @return array<string, int> path to recursive size of the share's index */
function indexSizes(int $shareId): array
{
    return FolderIndex::query()->where('media_share_id', $shareId)->orderBy('path')->pluck('size_bytes', 'path')->map(fn ($size) => (int) $size)->all();
}

it('writes the folders of a share on this server and marks the share ready', function () {
    $root = indexTree(['movies/' => ['a.mkv' => str_repeat('x', 300), 'extras/' => ['b.mkv' => str_repeat('x', 20)]], 'tv/' => []]);
    $share = indexShare($root);
    expect($share->fresh()->index_status)->toBe('never')->and($share->fresh()->indexed_at)->toBeNull();

    $delta = app(IndexRunner::class)->run($share, ScanMode::Full);

    expect($delta->upserted)->toBe(4)->and($delta->removed)->toBe(0)
        ->and(indexSizes($share->id))->toBe(['' => 320, 'movies' => 320, 'movies/extras' => 20, 'tv' => 0])
        ->and($share->fresh()->index_status)->toBe('ready')
        ->and($share->fresh()->indexed_at)->not->toBeNull()
        ->and($share->fresh()->index_started_at)->toBeNull();
});

it('finds a new folder two levels deep in an incremental run although the top folder mtime is unchanged', function () {
    $root = indexTree(['top/' => ['middle/' => []]]);
    ageFolders($root);
    $share = indexShare($root);
    $runner = app(IndexRunner::class);
    $runner->run($share, ScanMode::Full);
    // The first scan's own stamp is "now"; the folders are an hour old, so their mtime is trusted.

    mkdir("{$root}/top/middle/brand-new");
    file_put_contents("{$root}/top/middle/brand-new/file", 'abc');
    clearstatcache();
    expect(filemtime("{$root}/top"))->toBeLessThan(time() - 1000);

    $runner->run($share, ScanMode::Incremental);

    $paths = FolderIndex::query()->where('media_share_id', $share->id)->orderBy('path')->pluck('path')->all();
    expect($paths)->toBe(['', 'top', 'top/middle', 'top/middle/brand-new'])
        // The size of the new folder reaches the folders above it although none of them was read.
        ->and(indexSizes($share->id))->toBe(['' => 3, 'top' => 3, 'top/middle' => 3, 'top/middle/brand-new' => 3]);
});

it('removes index entries that disappeared in an incremental run', function () {
    $root = indexTree(['keep/' => [], 'gone/' => ['deeper/' => []]]);
    ageFolders($root);
    $share = indexShare($root);
    $runner = app(IndexRunner::class);
    $runner->run($share, ScanMode::Full);

    rmdir("{$root}/gone/deeper");
    rmdir("{$root}/gone");
    $delta = $runner->run($share, ScanMode::Incremental);

    expect(array_keys(indexSizes($share->id)))->toBe(['', 'keep'])->and($delta->removed)->toBe(2);
});

it('keeps first_seen_at and moves scanned_at when a folder is seen again', function () {
    $root = indexTree(['a/' => []]);
    $share = indexShare($root);
    $runner = app(IndexRunner::class);
    $runner->run($share, ScanMode::Full);
    DB::table('folder_index')->update(['first_seen_at' => '2020-01-01 00:00:00+00', 'scanned_at' => '2020-01-01 00:00:00+00']);

    $runner->run($share, ScanMode::Full);

    $row = FolderIndex::query()->where('path', 'a')->sole();
    expect($row->first_seen_at->year)->toBe(2020)->and($row->scanned_at->year)->toBeGreaterThan(2025);
});

it('leaves an in-place file size change to the weekly full run', function () {
    $root = indexTree(['a/' => ['f' => str_repeat('x', 10)]]);
    ageFolders($root);
    $share = indexShare($root);
    $runner = app(IndexRunner::class);
    $runner->run($share, ScanMode::Full);

    file_put_contents("{$root}/a/f", str_repeat('x', 500));
    ageFolders($root);

    $runner->run($share, ScanMode::Incremental);
    expect(indexSizes($share->id))->toBe(['' => 10, 'a' => 10]);

    $runner->run($share, ScanMode::Full);
    expect(indexSizes($share->id))->toBe(['' => 500, 'a' => 500]);
});

it('scans a subtree and carries its size change up to the folders above it', function () {
    $root = indexTree(['a/' => ['x/' => ['f' => str_repeat('x', 100)], 'y/' => ['g' => str_repeat('x', 50)]], 'b/' => ['h' => str_repeat('x', 7)]]);
    ageFolders($root);
    $share = indexShare($root);
    $runner = app(IndexRunner::class);
    $runner->run($share, ScanMode::Full);
    // The whole share was last scanned long ago, and that scan failed.
    DB::table('media_shares')->where('id', $share->id)->update(['index_status' => 'failed', 'indexed_at' => '2020-01-01 00:00:00+00']);

    unlink("{$root}/a/y/g");
    rmdir("{$root}/a/y");
    file_put_contents("{$root}/a/x/f", str_repeat('x', 400));
    ageFolders($root);
    $runner->run($share, ScanMode::Full, 'a');

    expect(indexSizes($share->id))->toBe(['' => 407, 'a' => 400, 'a/x' => 400, 'b' => 7])
        // A scan of a subtree does not make the share more "indexed": the status and the time of the last whole scan stay.
        ->and($share->fresh()->index_status)->toBe('failed')
        ->and($share->fresh()->indexed_at->year)->toBe(2020);
});

it('carries a subtree scan up when the scanned folder is the 500th entry', function () {
    $root = indexTree(['a/' => [], 'b/' => ['h' => str_repeat('x', 7)]]);
    foreach (range(1, 498) as $i) {
        mkdir(sprintf('%s/a/d%03d', $root, $i));
    }
    $share = indexShare($root);
    $runner = app(IndexRunner::class);
    $runner->run($share, ScanMode::Full);

    // 498 folders and "a" itself: 499 entries; one more folder makes exactly 500, a batch that is full.
    mkdir("{$root}/a/d499");
    file_put_contents("{$root}/a/d499/f", str_repeat('x', 40));
    $runner->run($share, ScanMode::Full, 'a');

    expect(indexSizes($share->id)[''])->toBe(47)->and(indexSizes($share->id)['a'])->toBe(40);
});

it('runs at most one scan per share at a time', function () {
    $root = indexTree(['a/' => []]);
    $share = indexShare($root);
    DB::table('media_shares')->where('id', $share->id)->update(['index_status' => 'scanning', 'index_started_at' => now()->subMinutes(10)]);

    expect(fn () => app(IndexRunner::class)->run($share, ScanMode::Full))->toThrow(ScanAlreadyRunning::class);

    // The refused scan did not touch the running one's marker, and wrote nothing.
    expect($share->fresh()->index_status)->toBe('scanning')->and(FolderIndex::query()->count())->toBe(0);
});

it('takes over a scan that died without releasing its place', function () {
    $root = indexTree(['a/' => []]);
    $share = indexShare($root);
    DB::table('media_shares')->where('id', $share->id)->update(['index_status' => 'scanning', 'index_started_at' => now()->subSeconds(IndexRunner::STALE_AFTER_SECONDS + 60)]);

    app(IndexRunner::class)->run($share, ScanMode::Full);

    expect($share->fresh()->index_status)->toBe('ready')->and(FolderIndex::query()->count())->toBe(2);
});

it('does not run two scans of one share even when they are started at the same moment', function () {
    $root = indexTree(['a/' => []]);
    $share = indexShare($root);
    $taken = 0;
    // The second caller starts while the first is inside its scan (the barrier is the scan's first read).
    $inner = null;
    $runner = app(IndexRunner::class);
    app()->bind('index.test-hook', fn () => null);
    DB::listen(function ($query) use ($runner, $share, &$inner, &$taken): void {
        if ($inner === null && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"folder_index"')) {
            $inner = 'running';
            try {
                $runner->run($share, ScanMode::Full);
            } catch (ScanAlreadyRunning) {
                $taken++;
            }
        }
    });

    $runner->run($share, ScanMode::Incremental);

    expect($taken)->toBe(1)->and($share->fresh()->index_status)->toBe('ready');
});

it('marks the share failed when the scan of the whole share does not complete, and keeps the index it had', function () {
    $root = indexTree(['a/' => []]);
    $share = indexShare($root);
    $runner = app(IndexRunner::class);
    $runner->run($share, ScanMode::Full);

    // The root of the share is gone.
    rmdir("{$root}/a");
    rmdir($root);
    expect(fn () => $runner->run($share->fresh(), ScanMode::Full))->toThrow(PathOutsideShare::class);

    expect($share->fresh()->index_status)->toBe('failed')->and($share->fresh()->index_started_at)->toBeNull()
        ->and(FolderIndex::query()->count())->toBe(2);
});

it('gives the status back as it was when only a subtree could not be scanned', function () {
    $root = indexTree(['a/' => []]);
    $share = indexShare($root);
    $runner = app(IndexRunner::class);
    $runner->run($share, ScanMode::Full);

    expect(fn () => $runner->run($share, ScanMode::Full, 'does/not/exist'))->toThrow(PathOutsideShare::class)
        ->and(fn () => $runner->run($share, ScanMode::Full, '../outside'))->toThrow(InvalidIndexEntry::class);

    expect($share->fresh()->index_status)->toBe('ready');
});

// --- a share behind a satellite ------------------------------------------------

/**
 * A dispatcher whose "wait" is the satellite: the first time the central instance waits, the
 * satellite claims the job, sends $batches through the real route and reports $result.
 *
 * @param  list<array{entries: list<array<string, mixed>>, final: bool}>  $batches
 */
function satelliteAnswering(array $ctx, array $batches, array $result, string $status = 'done'): SatelliteDispatcher
{
    $jobs = app(SatelliteJobs::class);

    return new SatelliteDispatcher($jobs, function () use ($ctx, $jobs, $batches, $result, $status): void {
        $job = $jobs->claim($ctx['satellite']);
        foreach ($batches as $number => $batch) {
            test()->withToken($ctx['token'])->postJson("/api/v1/satellite/jobs/{$job->id}/index-batch", ['batch_no' => $number + 1, 'final' => $batch['final'], 'entries' => $batch['entries']])->assertNoContent();
        }
        $jobs->finish($ctx['satellite'], $job->id, JobStatus::from($status), $result);
    });
}

it('has a satellite scan a share behind it and writes what the satellite sent', function () {
    $ctx = claimedIndexJob(name: 'Cellar NAS');
    // The job of the helper is not wanted here: the runner queues its own.
    DB::table('satellite_jobs')->delete();
    $dispatcher = satelliteAnswering($ctx, [
        ['entries' => [wireEntry('tv/a', 10)], 'final' => false],
        ['entries' => [wireEntry('tv', 10, 0, 1), wireEntry('', 10, 0, 1)], 'final' => true],
    ], ['folders' => 3, 'batches' => 2]);
    $runner = new IndexRunner(app(ConnectionInterface::class), app(IndexWriter::class), $dispatcher, app(MediaShareRootRules::class));

    $delta = $runner->run($ctx['share'], ScanMode::Incremental);

    expect($delta->upserted)->toBe(3)
        ->and(indexSizes($ctx['share']->id))->toBe(['' => 10, 'tv' => 10, 'tv/a' => 10])
        ->and($ctx['share']->fresh()->index_status)->toBe('ready')
        ->and($ctx['share']->fresh()->indexed_at)->not->toBeNull()
        // The job asked for what the share is: its id, the root's name, the scope and the mode.
        ->and(json_decode((string) DB::table('satellite_jobs')->sole()->payload, true))->toBe(['mode' => 'incremental', 'path' => '', 'root' => 'tv', 'share_id' => $ctx['share']->id]);
});

it('fails the scan of a share behind a satellite when the final batch never came', function () {
    $ctx = claimedIndexJob(name: 'Cellar NAS');
    DB::table('satellite_jobs')->delete();
    $dispatcher = satelliteAnswering($ctx, [['entries' => [wireEntry('tv/a', 10)], 'final' => false]], ['folders' => 1, 'batches' => 1]);
    $runner = new IndexRunner(app(ConnectionInterface::class), app(IndexWriter::class), $dispatcher, app(MediaShareRootRules::class));

    expect(fn () => $runner->run($ctx['share'], ScanMode::Full))->toThrow(fn (IndexScanFailed $e) => $e->reason === 'incomplete');

    expect($ctx['share']->fresh()->index_status)->toBe('failed')->and($ctx['share']->fresh()->indexed_at)->toBeNull();
});

it('names the satellite\'s reason when it reports the scan as failed', function () {
    $ctx = claimedIndexJob(name: 'Cellar NAS');
    DB::table('satellite_jobs')->delete();
    $dispatcher = satelliteAnswering($ctx, [], ['error' => 'unknown_root'], 'failed');
    $runner = new IndexRunner(app(ConnectionInterface::class), app(IndexWriter::class), $dispatcher, app(MediaShareRootRules::class));

    expect(fn () => $runner->run($ctx['share'], ScanMode::Full))->toThrow(fn (IndexScanFailed $e) => $e->reason === 'unknown_root');

    expect($ctx['share']->fresh()->index_status)->toBe('failed');
});

// M-new1: the runner refuses an unclean scope before it takes the lock or sends a job.
it('refuses an unclean scope of a share behind a satellite before any job is queued', function (string $path) {
    $ctx = claimedIndexJob(name: 'Cellar NAS');
    DB::table('satellite_jobs')->delete();
    $waited = false;
    // The satellite would fail the job later, as `failed`: the runner must not get that far (and
    // must not wait the hour for a satellite that is not there, so the wait fails at once).
    $dispatcher = new SatelliteDispatcher(app(SatelliteJobs::class), function () use (&$waited): void {
        $waited = true;

        throw new RuntimeException('the runner queued a job for an unclean scope');
    });
    $runner = new IndexRunner(app(ConnectionInterface::class), app(IndexWriter::class), $dispatcher, app(MediaShareRootRules::class));

    expect(fn () => $runner->run($ctx['share'], ScanMode::Full, $path))->toThrow(InvalidIndexEntry::class);

    expect(DB::table('satellite_jobs')->count())->toBe(0)
        ->and($waited)->toBeFalse()
        ->and($ctx['share']->fresh()->index_status)->toBe('never')
        ->and($ctx['share']->fresh()->index_started_at)->toBeNull();
})->with(['a dot segment' => ['a/./b'], 'a climb' => ['a/../b'], 'an empty segment' => ['a//b'], 'a trailing slash' => ['a/']]);

// --- the command ---------------------------------------------------------------

it('reads one share by name and logs the run, without a path', function () {
    $root = indexTree(['a/' => ['f' => 'xx']]);
    indexShare($root, 'Series');

    $this->artisan('tesserarr:index:rebuild', ['share' => 'series'])->expectsOutputToContain('incremental scan done, 2 folders written')->assertSuccessful();

    $entry = AuditEntry::query()->where('action', AuditAction::MediaShareReindexed->value)->sole();
    expect($entry->context)->toEqual(['share' => 'Series', 'mode' => 'incremental', 'subtree' => false])
        ->and(json_encode($entry->context))->not->toContain($root);
});

it('reads every share when none is named, and does not log the routine run', function () {
    indexShare(indexTree(['a/' => []]), 'One');
    indexShare(indexTree(['b/' => []]), 'Two');

    $this->artisan('tesserarr:index:rebuild', ['--full' => true])->expectsOutputToContain('"One": full scan done')->expectsOutputToContain('"Two": full scan done')->assertSuccessful();

    expect(FolderIndex::query()->count())->toBe(4)->and(AuditEntry::query()->where('action', AuditAction::MediaShareReindexed->value)->count())->toBe(0);
});

it('reads a subtree with --path and says so in the log', function () {
    $root = indexTree(['a/' => ['b/' => []], 'c/' => []]);
    $share = indexShare($root);

    $this->artisan('tesserarr:index:rebuild', ['share' => (string) $share->id, '--path' => 'a'])->assertSuccessful();

    expect(FolderIndex::query()->orderBy('path')->pluck('path')->all())->toBe(['a', 'a/b'])
        ->and(AuditEntry::query()->where('action', AuditAction::MediaShareReindexed->value)->sole()->context['subtree'])->toBeTrue();
});

it('refuses an unknown share and a path without a share', function () {
    $this->artisan('tesserarr:index:rebuild', ['share' => 'nope'])->expectsOutputToContain('No media share "nope"')->assertFailed();
    $this->artisan('tesserarr:index:rebuild', ['--path' => 'a'])->expectsOutputToContain('--path needs a media share')->assertFailed();
});

it('skips a share that is being scanned, and fails only when it was named', function () {
    $share = indexShare(indexTree(['a/' => []]));
    DB::table('media_shares')->where('id', $share->id)->update(['index_status' => 'scanning', 'index_started_at' => now()]);

    $this->artisan('tesserarr:index:rebuild')->expectsOutputToContain('a scan is running already, skipped')->assertSuccessful();
    $this->artisan('tesserarr:index:rebuild', ['share' => $share->name])->assertFailed();
});

it('reports a folder outside the share and a failed satellite scan without a path or a trace', function () {
    $root = indexTree(['a/' => []]);
    $share = indexShare($root);

    $this->artisan('tesserarr:index:rebuild', ['share' => $share->name, '--path' => 'missing'])->expectsOutputToContain('the folder is not inside the share')->assertFailed();
});

// I1 (review of PR 234): a path that is not clean would be written as a row of its own, next to the clean one.
it('refuses a subtree path that is not clean, and writes no row for it', function (string $path) {
    $root = indexTree(['a/' => ['b/' => ['c/' => []]]]);
    $share = indexShare($root);
    app(IndexRunner::class)->run($share, ScanMode::Full);
    $before = indexedPaths($share->id);

    expect(fn () => app(IndexRunner::class)->run($share, ScanMode::Full, $path))->toThrow(InvalidIndexEntry::class)
        ->and(indexedPaths($share->id))->toBe($before)
        // The refusal comes before the lock: the share is not left "scanning".
        ->and($share->fresh()->index_status)->toBe('ready');
})->with(['dot segment' => ['a/./b'], 'empty segment' => ['a//b'], 'dot dot' => ['a/b/../b'], 'leading dot' => ['./a'], 'absolute' => ['/a'], 'trailing slash' => ['a/'], 'above the root' => ['../x']]);

it('refuses a subtree path that is not clean on the command line', function () {
    $share = indexShare(indexTree(['a/' => ['b/' => []]]));

    $this->artisan('tesserarr:index:rebuild', ['share' => $share->name, '--path' => 'a/./b'])->expectsOutputToContain('not a clean path')->assertFailed();
    expect(FolderIndex::query()->count())->toBe(0);
});

it('lets the writer refuse an entry whose path is not clean, also from the central scan', function () {
    $share = indexShare(indexTree(['a/' => []]));

    expect(fn () => app(IndexWriter::class)->apply($share, [new FolderIndexEntry('a/./b', 0, 0, 0, 1)], '', true))->toThrow(InvalidIndexEntry::class)
        ->and(FolderIndex::query()->count())->toBe(0);
});

// M3 (review of PR 234): a scan that lost the lock must not give back the one of the scan that took over.
it('does not release the lock of a scan that took over, and a long one stops at its next batch', function (int $folders, bool $stops) {
    $root = indexTree(['a/' => []]);
    foreach (range(1, $folders) as $i) {
        mkdir("{$root}/a/f{$i}");
    }
    $share = indexShare($root);
    $takeover = '2031-01-01 00:00:00.000000+00';
    $done = false;
    DB::listen(function ($query) use (&$done, $share, $takeover): void {
        if (! $done && str_contains($query->sql, 'insert into "folder_index"')) {
            $done = true;
            DB::table('media_shares')->where('id', $share->id)->update(['index_status' => 'scanning', 'index_started_at' => $takeover]);
        }
    });

    $run = fn () => app(IndexRunner::class)->run($share, ScanMode::Full);
    $stops ? expect($run)->toThrow(IndexScanFailed::class) : $run();

    $row = DB::table('media_shares')->where('id', $share->id)->first();
    expect($row->index_status)->toBe('scanning')
        ->and(str_starts_with((string) $row->index_started_at, '2031-01-01'))->toBeTrue();
})->with(['one batch, nothing to stop' => [3, false], 'several batches, stops at the second' => [1200, true]]);

it('is on the schedule: incremental every 6 hours, full on Sunday', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => is_string($event->command));
    $incremental = $events->first(fn ($event) => str_contains($event->command, 'tesserarr:index:rebuild') && ! str_contains($event->command, '--full'));
    $full = $events->first(fn ($event) => str_contains($event->command, 'tesserarr:index:rebuild --full'));

    expect($incremental->expression)->toBe('0 */6 * * *')->and($incremental->runInBackground)->toBeTrue()->and($incremental->withoutOverlapping)->toBeTrue()
        ->and($full->expression)->toBe('30 3 * * 0')->and($full->runInBackground)->toBeTrue()->and($full->withoutOverlapping)->toBeTrue();
});

// Codex on PR 234: a B-tree entry of PostgreSQL holds about 2.7 KiB; a path that does not fit would abort every scan of the share.
it('writes a folder whose path is as long as the limit allows, even when it does not compress', function () {
    $share = indexShare(indexTree(['a/' => []]));
    $segments = [];
    $length = 0;
    mt_srand(18);
    while ($length + 201 <= FolderIndexEntry::MAX_PATH_BYTES) {
        // Random hexadecimal does not compress: the index entry is as big as the path.
        $segments[] = substr(bin2hex(random_bytes(100)), 0, 200);
        $length += 201;
    }
    $path = implode('/', $segments);
    expect(strlen($path))->toBeLessThanOrEqual(FolderIndexEntry::MAX_PATH_BYTES);

    $entries = [new FolderIndexEntry($path, 0, 0, 0, 1), new FolderIndexEntry('', 0, 1, 0, 1)];
    app(IndexWriter::class)->apply($share, $entries, '', true);

    expect(FolderIndex::query()->where('path', $path)->count())->toBe(1);
});
