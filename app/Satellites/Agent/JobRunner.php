<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

use App\Execution\PathOutsideShare;
use App\Execution\PathResolver;
use App\Satellites\JobType;
use App\Satellites\Protocol;
use Throwable;

/**
 * Runs one job on the satellite. Read-only: nothing here changes a file
 * (Spec 16.2).
 *
 * The satellite trusts the central instance's decision but not its paths: a
 * root must be one of its own LocalRoots (`unknown_root`), and the path below
 * it is resolved by the one PathResolver the central instance uses too, so a
 * `..` or a link out of the root fails with `path_outside_share`. The
 * satellite lists the RETURNED path, never a re-joined one.
 */
final class JobRunner
{
    /** The most entries one listing returns; more is `truncated`. */
    public const MAX_ENTRIES = 1000;

    /**
     * The most one listing weighs as JSON, well below what the central instance
     * takes (SubmitResultController::MAX_RESULT_BYTES): names are up to 255
     * bytes and JSON escapes non-ASCII text, so the count alone does not bound it.
     */
    public const MAX_LISTING_BYTES = 200_000;

    public function __construct(
        private readonly LocalRoots $roots,
        private readonly string $version,
    ) {}

    /**
     * What this satellite really runs, named in every heartbeat. A type
     * missing here is `failed: unsupported` when it is queued. The Syncthing
     * check comes with task 19.
     *
     * @return list<string>
     */
    public static function capabilities(): array
    {
        return [JobType::Probe->value, JobType::IndexScan->value];
    }

    /** @param array<string, mixed> $payload */
    public function run(string $type, array $payload): JobOutcome
    {
        try {
            return match (JobType::tryFrom($type)) {
                JobType::Probe => $this->probe(),
                JobType::IndexScan => $this->indexScan($payload),
                JobType::SyncthingCheck => JobOutcome::failed('not_implemented'),
                null => JobOutcome::failed('unsupported'),
            };
        } catch (Throwable) {
            // Never the message: it may hold a path of this machine.
            return JobOutcome::failed('internal_error');
        }
    }

    private function probe(): JobOutcome
    {
        return JobOutcome::done([
            'ok' => true,
            'version' => $this->version,
            'protocol' => Protocol::SUPPORTED[0],
            'roots' => $this->roots->names(),
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function indexScan(array $payload): JobOutcome
    {
        $root = $payload['root'] ?? null;
        $path = $payload['path'] ?? '';
        $mode = $payload['mode'] ?? 'incremental';

        if (! is_string($root) || $root === '' || ! is_string($path) || ! in_array($mode, ['incremental', 'full'], true)) {
            return JobOutcome::failed('invalid_payload');
        }
        if (! $this->roots->has($root)) {
            return JobOutcome::failed('unknown_root');
        }

        try {
            $resolved = PathResolver::resolveWithin($this->roots->path($root), $path);
        } catch (PathOutsideShare $e) {
            // A mistyped or unreadable root is a setup error of this machine, not a path escape.
            return JobOutcome::failed($e->reason === PathOutsideShare::UNREADABLE_ROOT ? 'root_unavailable' : 'path_outside_share');
        }

        if (! is_dir($resolved)) {
            return JobOutcome::failed('not_a_directory');
        }

        return $this->list($resolved, $path);
    }

    private function list(string $directory, string $relative): JobOutcome
    {
        // Read the names one by one and stop after MAX_ENTRIES: a folder with millions of
        // entries must not cost the memory or the time of reading all of them.
        $handle = @opendir($directory);
        if ($handle === false) {
            return JobOutcome::failed('unreadable');
        }

        $names = [];
        $skipped = 0;
        $more = false;
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            // JSON cannot carry a name that is not UTF-8.
            if (! mb_check_encoding($name, 'UTF-8')) {
                $skipped++;

                continue;
            }
            $names[] = $name;
            // Keep the smallest MAX_ENTRIES names in sorted order, whatever order the
            // directory is read in: memory stays bounded at twice that.
            if (count($names) >= 2 * self::MAX_ENTRIES) {
                sort($names, SORT_STRING);
                $names = array_slice($names, 0, self::MAX_ENTRIES);
                $more = true;
            }
        }
        closedir($handle);
        sort($names, SORT_STRING);
        if (count($names) > self::MAX_ENTRIES) {
            $names = array_slice($names, 0, self::MAX_ENTRIES);
            $more = true;
        }

        $entries = [];
        foreach ($names as $name) {
            $full = $directory.'/'.$name;
            $entries[] = ['name' => $name, 'type' => match (true) {
                is_link($full) => 'link',
                is_dir($full) => 'dir',
                is_file($full) => 'file',
                default => 'other',
            }];
        }

        $kept = [];
        $weight = 0;
        foreach ($entries as $entry) {
            $weight += strlen((string) json_encode($entry)) + 1;
            if (count($kept) >= self::MAX_ENTRIES || $weight > self::MAX_LISTING_BYTES) {
                break;
            }
            $kept[] = $entry;
        }

        return JobOutcome::done([
            'path' => $relative,
            'entries' => $kept,
            'truncated' => $more || count($kept) < count($entries),
            'skipped' => $skipped,
        ]);
    }
}
