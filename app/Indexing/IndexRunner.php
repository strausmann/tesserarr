<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use App\Execution\PathOutsideShare;
use App\MediaShares\MediaShare;
use App\MediaShares\MediaShareRootRules;
use App\MediaShares\SiteType;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteDispatcher;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Runs one scan of a media share (task 18a), wherever its files are, and
 * keeps the share's `index_status` honest.
 *
 * - At most one scan per share: the status `scanning` is taken with one
 *   conditional UPDATE, so two callers cannot both get it. A scan that died
 *   without releasing it is taken over after STALE_AFTER_SECONDS.
 * - A share on this server is scanned here, in batches into IndexWriter. A
 *   share behind a satellite gets an `index_scan` job; the satellite scans and
 *   sends batches to IndexBatchController, and the job's end ends the scan. The
 *   scan counts as complete only if the final batch arrived.
 * - A scan of the whole share ends in `ready` (and `indexed_at`) or `failed`.
 *   A scan of a subtree gives the status back as it was: it does not make the
 *   rest of the share any more or less indexed.
 *
 * Long runs: call it from a command or a short-lived process, not from a queue
 * worker with a short retry_after and not from a web request. Everything else
 * (the scheduler, tesserarr:index:rebuild) does.
 */
final class IndexRunner
{
    /** A scan that holds the status longer than this is taken to have died. */
    public const STALE_AFTER_SECONDS = 7200;

    /** How long the central instance waits for a satellite to finish a scan. */
    public const SATELLITE_TIMEOUT_SECONDS = 3600;

    /** Entries per write, as many as a satellite may send in a batch. */
    public const BATCH_SIZE = 500;

    /**
     * The most folders one share's index takes (config `tesserarr.index.max_entries`). A media library has some ten
     * thousand folders, a very large one a hundred thousand; the ceiling is well above that and keeps a satellite, or
     * a root set too high, from filling the database.
     */
    public const MAX_ENTRIES = 500_000;

    public static function maxEntries(): int
    {
        return (int) config('tesserarr.index.max_entries', self::MAX_ENTRIES);
    }

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly IndexWriter $writer,
        private readonly SatelliteDispatcher $dispatcher,
        private readonly MediaShareRootRules $rules,
    ) {}

    /** Whether a scan of $share holds the status and is not taken to have died (the same rule as the takeover in acquire()). */
    public static function isScanning(MediaShare $share): bool
    {
        $started = $share->index_started_at;

        return $share->index_status === 'scanning'
            && $started !== null
            && $started->greaterThanOrEqualTo(now()->subSeconds(self::STALE_AFTER_SECONDS));
    }

    /**
     * @throws InvalidIndexEntry when the scope is not a clean relative path (no '.', '..', empty segment, leading or trailing slash)
     * @throws ScanAlreadyRunning
     * @throws IndexScanFailed
     * @throws PathOutsideShare on a folder of a share on this server that is outside or missing
     */
    public function run(MediaShare $share, ScanMode $mode, string $scopePath = ''): IndexDelta
    {
        // Before the lock: a path that is not clean is refused without touching the share.
        FolderIndexEntry::assertCleanPath($scopePath);
        [$previous, $token] = $this->acquire($share);

        try {
            $delta = $share->site_type === SiteType::Central
                ? $this->runCentral($share, $mode, $scopePath, $token)
                : $this->runSatellite($share, $mode, $scopePath);
        } catch (Throwable $failure) {
            $this->release($share, $token, $scopePath === '' ? 'failed' : $previous, false);

            throw $failure;
        }

        $this->release($share, $token, $scopePath === '' ? 'ready' : $previous, $scopePath === '');

        return $delta;
    }

    /**
     * Takes the status `scanning`.
     *
     * @return array{string, string} the status it had, and the token of this scan: the moment it started, which
     *                               only this scan (or the one that takes over from it) can have
     */
    private function acquire(MediaShare $share): array
    {
        $now = now();
        $token = $now->format('Y-m-d H:i:s.uP');
        $stale = $now->copy()->subSeconds(self::STALE_AFTER_SECONDS);
        $previous = (string) $this->db->table('media_shares')->where('id', $share->getKey())->value('index_status');

        $taken = $this->db->table('media_shares')
            ->where('id', $share->getKey())
            ->where(function ($free) use ($stale): void {
                $free->where('index_status', '<>', 'scanning')
                    ->orWhereNull('index_started_at')
                    ->orWhere('index_started_at', '<', $stale);
            })
            ->update(['index_status' => 'scanning', 'index_started_at' => $token]);

        if ($taken === 0) {
            throw new ScanAlreadyRunning;
        }

        // A takeover of a dead scan leaves no honest "previous": it was never finished.
        return [in_array($previous, ['ready', 'failed'], true) ? $previous : 'never', $token];
    }

    /** Gives the lock back, but only the one this scan holds: after a takeover it belongs to the other scan. */
    private function release(MediaShare $share, string $token, string $status, bool $completeScan): void
    {
        $update = ['index_status' => $status, 'index_started_at' => null];
        if ($completeScan && $status === 'ready') {
            $update['indexed_at'] = now();
        }

        $this->db->table('media_shares')->where('id', $share->getKey())->where('index_started_at', $token)->update($update);
    }

    /**
     * Shows the scan is alive, so a long one is not taken over after STALE_AFTER_SECONDS: that is for a dead scan.
     * Does nothing but stop the scan when it lost the lock in the meantime.
     *
     * @throws IndexScanFailed
     */
    private function holdLock(MediaShare $share, string $token): string
    {
        $next = now()->format('Y-m-d H:i:s.uP');
        $held = $this->db->table('media_shares')->where('id', $share->getKey())->where('index_started_at', $token)->update(['index_started_at' => $next]);
        if ($held === 0) {
            throw new IndexScanFailed('lock_lost');
        }

        return $next;
    }

    /** @param string $token the lock token; moved on with every batch, so the caller releases with the latest */
    private function runCentral(MediaShare $share, ScanMode $mode, string $scopePath, string &$token): IndexDelta
    {
        // The folder rules are asked again, at the resolved path: the root may have become a link, and the allowed
        // roots may have changed, since the share was saved.
        $stored = (string) $share->root_path;
        $real = $this->rules->resolve($stored);
        $broken = $this->rules->refusal($stored, $real);
        if ($broken !== null) {
            throw new IndexScanFailed($broken->value);
        }
        // Fail closed: only a path the rules were asked about is read, never the stored one.
        if ($real === null) {
            throw PathOutsideShare::because(PathOutsideShare::UNREADABLE_ROOT);
        }

        $runStart = now();
        $known = $mode === ScanMode::Incremental ? $this->knownTree($share, $scopePath, $runStart->getTimestamp()) : null;

        $scanner = new FolderScanner;
        $delta = new IndexDelta;
        $batch = [];
        $max = self::maxEntries();
        $taken = 0;
        $bound = null;
        foreach ($scanner->scan($real, $scopePath, $mode, $known) as $entry) {
            if (++$taken > $max) {
                throw new IndexScanFailed('too_many_entries');
            }
            // Flush before adding: the scanned folder comes last and must be in the final batch.
            if (count($batch) >= self::BATCH_SIZE) {
                $delta = $delta->plus($this->write($share, $batch, $scopePath, false, $runStart, $bound));
                $token = $this->holdLock($share, $token);
                $batch = [];
            }
            $batch[] = $entry;
        }

        return $delta->plus($this->write($share, $batch, $scopePath, true, $runStart, $bound));
    }

    /**
     * One batch, unless the index of the share would then be past its ceiling: the batch is rolled back, and with
     * the last one what it would have removed and the rules it would have orphaned.
     *
     * @param  list<FolderIndexEntry>  $batch
     *
     * @throws IndexScanFailed
     */
    private function write(MediaShare $share, array $batch, string $scopePath, bool $final, CarbonInterface $runStart, ?int &$bound): IndexDelta
    {
        return $this->db->transaction(function () use ($share, $batch, $scopePath, $final, $runStart, &$bound): IndexDelta {
            $delta = $this->writer->apply($share, $batch, $scopePath, $final, $runStart);
            if ($this->writer->pastCeiling($share, $final, count($batch), $bound)) {
                throw new IndexScanFailed('too_many_entries');
            }

            return $delta;
        });
    }

    private function runSatellite(MediaShare $share, ScanMode $mode, string $scopePath): IndexDelta
    {
        $satellite = Satellite::query()->find($share->satellite_id);
        if ($satellite === null) {
            throw new IndexScanFailed('no_satellite');
        }

        $job = $this->dispatcher->run($satellite, JobType::IndexScan, [
            'share_id' => (int) $share->getKey(),
            'root' => (string) $share->root_name,
            'path' => $scopePath,
            'mode' => $mode->value,
        ], self::SATELLITE_TIMEOUT_SECONDS);

        if ($job->status !== JobStatus::Done) {
            $reason = is_array($job->result) && is_string($job->result['error'] ?? null) ? $job->result['error'] : $job->status->value;

            throw new IndexScanFailed($reason);
        }

        // The result alone is not enough: the final batch removes what disappeared, and it must have arrived.
        $complete = $this->db->table('satellite_index_batches')->where('satellite_job_id', $job->getKey())->where('final', true)->exists();
        if (! $complete) {
            throw new IndexScanFailed('incomplete');
        }

        $folders = is_array($job->result) ? ($job->result['folders'] ?? 0) : 0;

        return new IndexDelta(is_int($folders) ? $folders : 0);
    }

    /** What the table knows of the scope's subtree, for an incremental scan. */
    private function knownTree(MediaShare $share, string $scopePath, int $scannedAt): KnownTree
    {
        $rows = $this->db->table('folder_index')
            ->where('media_share_id', $share->getKey())
            ->when($scopePath !== '', function ($query) use ($scopePath): void {
                $query->where(function ($inScope) use ($scopePath): void {
                    $inScope->where('path', $scopePath)->orWhereRaw("path like ? escape '\\'", [addcslashes($scopePath, '\\%_').'/%']);
                });
            })
            ->selectRaw('path, entry_count, child_folder_count, size_bytes, extract(epoch from mtime)::bigint as mtime_epoch, extract(epoch from scanned_at)::bigint as scanned_epoch')
            ->cursor();

        $tree = new KnownTree;
        foreach ($rows as $row) {
            $tree->add(
                new FolderIndexEntry((string) $row->path, (int) $row->entry_count, (int) $row->child_folder_count, (int) $row->size_bytes, (int) $row->mtime_epoch),
                min((int) $row->scanned_epoch, $scannedAt),
            );
        }

        return $tree;
    }
}
