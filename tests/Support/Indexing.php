<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the folder index tests (task 18a): a real folder tree to scan,
| a way to age its folders so an incremental scan trusts their mtime, and a
| scan collected into a list. Loaded by tests/Pest.php.
*/

use App\Audit\Actor;
use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\Indexing\FolderScanner;
use App\Indexing\KnownTree;
use App\Indexing\ScanMode;
use App\MediaShares\MediaShare;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJob;
use App\Satellites\SatelliteJobs;
use App\Satellites\SatelliteRegistrar;

/**
 * Creates the files and folders of $tree below a new temp root and returns
 * the root. A key ending in '/' is a folder holding the array under it; a
 * string key is a file whose content is the value (its size is what counts).
 *
 * @param  array<string, mixed>  $tree
 */
function indexTree(array $tree, ?string $root = null): string
{
    $root ??= mediaShareRoot();
    foreach ($tree as $name => $content) {
        if (is_array($content)) {
            $folder = $root.'/'.rtrim((string) $name, '/');
            mkdir($folder, 0o755, true);
            indexTree($content, $folder);
        } else {
            file_put_contents($root.'/'.$name, $content);
        }
    }

    return $root;
}

/**
 * Sets the mtime of $root and every folder below it to one hour before the
 * test run began, so an unchanged folder is old enough to trust. The same
 * moment every time: aging a folder again must not look like a change.
 */
function ageFolders(string $root, ?int $at = null): void
{
    static $default = null;
    $default ??= time() - 3600;
    $at ??= $default;

    foreach (scandir($root) ?: [] as $name) {
        if ($name !== '.' && $name !== '..' && ! is_link($root.'/'.$name) && is_dir($root.'/'.$name)) {
            ageFolders($root.'/'.$name, $at);
        }
    }
    touch($root, $at);
}

/**
 * One scan collected by path.
 *
 * @return array<string, FolderIndexEntry>
 */
function scanned(string $root, string $path = '', ScanMode $mode = ScanMode::Full, ?KnownTree $known = null, ?FolderScanner $scanner = null): array
{
    $found = [];
    foreach (($scanner ?? new FolderScanner)->scan($root, $path, $mode, $known) as $entry) {
        $found[$entry->path] = $entry;
    }

    return $found;
}

/** What an earlier scan knew, as the next incremental scan is given it (read a moment ago). */
function knownFrom(array $entries): KnownTree
{
    return KnownTree::fromEntries($entries, time());
}

/** A media share on this server at $root. */
function indexShare(string $root, string $name = 'Series'): MediaShare
{
    return MediaShare::query()->create(['name' => $name, 'site_type' => 'central', 'root_path' => $root]);
}

/**
 * A satellite with a token, a share behind it, and an index_scan job it claimed.
 *
 * @return array{satellite: Satellite, token: string, share: MediaShare, job: SatelliteJob}
 */
function claimedIndexJob(string $path = '', string $name = 'Index NAS'): array
{
    $issued = app(SatelliteRegistrar::class)->register(Actor::cli('test'), $name);
    $satellite = $issued->satellite;
    $satellite->forceFill(['capabilities' => ['probe', 'index_scan'], 'protocol' => 1, 'last_seen_at' => now()])->save();
    $share = MediaShare::query()->create(['name' => "{$name} share", 'site_type' => 'satellite', 'satellite_id' => $satellite->id, 'root_name' => 'tv']);

    $jobs = app(SatelliteJobs::class);
    $job = $jobs->enqueue($satellite, JobType::IndexScan, ['share_id' => $share->id, 'root' => 'tv', 'path' => $path, 'mode' => 'full']);
    $jobs->claim($satellite);

    return ['satellite' => $satellite, 'token' => $issued->plainTextToken, 'share' => $share, 'job' => $job->fresh()];
}

/** The wire form of one folder entry. */
function wireEntry(string $path, int $size = 0, int $files = 0, int $folders = 0): array
{
    return ['path' => $path, 'entry_count' => $files + $folders, 'child_folder_count' => $folders, 'size_bytes' => $size, 'mtime' => 1_700_000_000];
}

function postBatch(array $ctx, int $no, array $entries, bool $final = false, ?int $jobId = null)
{
    return test()->withToken($ctx['token'])->postJson('/api/v1/satellite/jobs/'.($jobId ?? $ctx['job']->id).'/index-batch', ['batch_no' => $no, 'final' => $final, 'entries' => $entries]);
}

/** @return list<string> */
function indexedPaths(int $shareId): array
{
    return FolderIndex::query()->where('media_share_id', $shareId)->orderBy('path')->pluck('path')->all();
}
