<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

use App\Connections\ConnectionAddress;
use App\Connections\InvalidConnectionAddress;
use App\Connections\Probes\SyncthingProbe;
use App\Connections\Syncthing\SyncthingFolderReader;
use App\Execution\PathOutsideShare;
use App\Execution\PathResolver;
use App\Indexing\FolderIndexEntry;
use App\Indexing\FolderScanner;
use App\Indexing\InvalidIndexEntry;
use App\Indexing\KnownTree;
use App\Indexing\ScanMode;
use App\Satellites\JobType;
use App\Satellites\Protocol;
use Closure;
use SensitiveParameter;
use Throwable;

/**
 * Runs one job on the satellite. Read-only: nothing here changes a file
 * (Spec 16.2).
 *
 * The satellite trusts the central instance's decision but not its paths: a
 * root must be one of its own LocalRoots (`unknown_root`), and the path below
 * it is resolved by the one PathResolver the central instance uses too, so a
 * `..` or a link out of the root fails with `path_outside_share`. The
 * satellite reads the RETURNED path, never a re-joined one.
 *
 * An index scan (task 18a) reads the folder tree below the path with the very
 * FolderScanner the central instance uses, and sends the folders to it in
 * batches while it runs (IndexUplink). In incremental mode it remembers the
 * tree of its last scan of a whole root, in memory, and reads only the folders
 * whose mtime changed; after a restart the first scan reads everything. What the
 * central instance keeps does not depend on that memory: a scan always reports
 * the complete tree, the memory only saves the reading.
 */
final class JobRunner
{
    /** @var array<string, KnownTree> the tree the last scan of a whole root found, by root name */
    private array $remembered = [];

    /**
     * @param  (Closure(int): void)|null  $sleep  waits that many seconds between two tries to send a batch; null really sleeps
     * @param  (Closure(): int)|null  $clock  the time in seconds, for the sign of life of a long scan; null is time()
     */
    public function __construct(
        private readonly LocalRoots $roots,
        private readonly string $version,
        private readonly ?CentralClient $central = null,
        private readonly ?Closure $sleep = null,
        private readonly ?Closure $clock = null,
        #[SensitiveParameter] private readonly ?string $syncthingKey = null,
        private readonly ?string $syncthingUrl = null,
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
        return [JobType::Probe->value, JobType::IndexScan->value, JobType::SyncthingCheck->value, JobType::SyncthingFolders->value];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  int|null  $jobId  the job's id: an index scan sends its batches to it
     * @param  (Closure(): void)|null  $alive  called while a long job runs, so the container stays healthy
     */
    public function run(string $type, array $payload, ?int $jobId = null, ?Closure $alive = null): JobOutcome
    {
        try {
            return match (JobType::tryFrom($type)) {
                JobType::Probe => $this->probe(),
                JobType::IndexScan => $this->indexScan($payload, $jobId, $alive),
                JobType::SyncthingCheck => $this->syncthingCheck($payload),
                JobType::SyncthingFolders => $this->syncthingFolders($payload),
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

    /**
     * The Syncthing next to this satellite (task 19): the job names the address, the key is this
     * satellite's own (TESSERARR_SATELLITE_SYNCTHING_API_KEY) and is sent to that address only. The
     * answer has the form of a probe result; what Syncthing said is not in it.
     *
     * @param  array<string, mixed>  $payload
     */
    private function syncthingCheck(array $payload): JobOutcome
    {
        try {
            $base = ConnectionAddress::parse($payload['base_url'] ?? null);
        } catch (InvalidConnectionAddress) {
            return JobOutcome::failed('invalid_payload');
        }

        // The key is this satellite's own: it goes to its own Syncthing and nowhere else, whatever the job says.
        if ($this->syncthingUrl === null || ! ConnectionAddress::sameAddress($this->syncthingUrl, $base)) {
            return JobOutcome::failed('address_not_allowed');
        }

        return JobOutcome::done((new SyncthingProbe)->check($base, $this->syncthingKey)->toArray());
    }

    /**
     * The folders of the Syncthing next to this satellite (P14), read-only: the same address rule and the same key
     * as the check. The answer is the fixed shape of SyncthingFolderReader; a failure is one class of its vocabulary,
     * never a message of the service.
     *
     * @param  array<string, mixed>  $payload
     */
    private function syncthingFolders(array $payload): JobOutcome
    {
        try {
            $base = ConnectionAddress::parse($payload['base_url'] ?? null);
        } catch (InvalidConnectionAddress) {
            return JobOutcome::failed('invalid_payload');
        }
        if ($this->syncthingUrl === null || ! ConnectionAddress::sameAddress($this->syncthingUrl, $base)) {
            return JobOutcome::failed('address_not_allowed');
        }

        return JobOutcome::done((new SyncthingFolderReader)->read($base, $this->syncthingKey));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  (Closure(): void)|null  $alive
     */
    private function indexScan(array $payload, ?int $jobId, ?Closure $alive): JobOutcome
    {
        $root = $payload['root'] ?? null;
        $path = $payload['path'] ?? '';
        $modeName = $payload['mode'] ?? 'incremental';

        $mode = is_string($modeName) ? ScanMode::tryFrom($modeName) : null;
        if (! is_string($root) || $root === '' || ! is_string($path) || $mode === null) {
            return JobOutcome::failed('invalid_payload');
        }
        if (! $this->roots->has($root)) {
            return JobOutcome::failed('unknown_root');
        }

        try {
            // The same rule the central instance applies: no two spellings of one folder.
            FolderIndexEntry::assertCleanPath($path);
        } catch (InvalidIndexEntry) {
            return JobOutcome::failed('invalid_payload');
        }

        $rootPath = $this->roots->path($root);
        try {
            $resolved = PathResolver::resolveWithin($rootPath, $path);
        } catch (PathOutsideShare $e) {
            // A mistyped or unreadable root is a setup error of this machine, not a path escape.
            return JobOutcome::failed($e->reason === PathOutsideShare::UNREADABLE_ROOT ? 'root_unavailable' : 'path_outside_share');
        }

        if (! is_dir($resolved)) {
            return JobOutcome::failed('not_a_directory');
        }
        if ($this->central === null || $jobId === null) {
            return JobOutcome::failed('no_uplink');
        }

        $scope = $path;
        $uplink = new IndexUplink($this->central, $jobId, $this->sleep, $alive, $this->clock);
        // A long listing sends no entry; the uplink then still shows the job is alive.
        $scanner = new FolderScanner(tick: static fn () => $uplink->tick());
        $found = [];
        $scannedAt = time();

        try {
            // The scanner resolves every folder through PathResolver again; nothing of $resolved is reused.
            foreach ($scanner->scan($rootPath, $scope, $mode, $mode === ScanMode::Incremental ? ($this->remembered[$root] ?? null) : null) as $entry) {
                $uplink->add($entry);
                $found[] = $entry;
            }
            $folders = $uplink->finish();
        } catch (PathOutsideShare) {
            return JobOutcome::failed('path_outside_share');
        } catch (UplinkFailed $failed) {
            return JobOutcome::failed($failed->reason, ['status' => $failed->status]);
        }

        // A scan of the whole root tells what the whole root looks like. A scan of a subtree puts its
        // findings in place of the old ones, or the next incremental scan would write the old picture back
        // over what the subtree scan corrected; with nothing to correct, the memory is dropped.
        if ($scope === '') {
            $this->remembered[$root] = KnownTree::fromEntries($found, $scannedAt);
        } elseif (! isset($this->remembered[$root]) || ! $this->remembered[$root]->replaceSubtree($scope, $found, $scannedAt)) {
            unset($this->remembered[$root]);
        }

        return JobOutcome::done([
            'folders' => $folders,
            'batches' => $uplink->batches(),
            'read' => $scanner->readdirCalls(),
            'skipped' => $scanner->skippedFolders(),
        ]);
    }
}
