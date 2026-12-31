<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\Satellite;

use App\Http\Controllers\Controller;
use App\Indexing\BatchRefused;
use App\Indexing\FolderIndexEntry;
use App\Indexing\IndexWriter;
use App\Indexing\InvalidIndexEntry;
use App\MediaShares\MediaShare;
use App\MediaShares\SiteType;
use App\Mfa\LiveSession;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJob;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * A batch of folders of a scan a satellite is running (Spec 16.2, task 18a).
 * Only for the token of the satellite that claimed the job; the one route of
 * the API that takes a body of up to 1 MiB (routes/api.php).
 */
final class IndexBatchController extends Controller
{
    /** The most entries one batch holds. */
    public const MAX_ENTRIES = 500;

    /** The highest batch number: far above what the largest index needs, signs of life of a long scan included. */
    public const MAX_BATCH_NO = 10_000;

    /** How long the bound of a running scan is remembered. */
    private const BOUND_SECONDS = 86_400;

    public function __construct(
        private readonly IndexWriter $writer,
        private readonly ConnectionInterface $db,
        private readonly Cache $cache,
    ) {}

    /**
     * Send a batch of folders of a scan.
     *
     * Only for an `index_scan` job the calling satellite claimed. A batch holds at
     * most 500 folders (`path`, `entry_count`, `child_folder_count`, `size_bytes`,
     * `mtime`); the body may weigh up to 1 MiB. The pair of job and `batch_no`
     * makes a batch idempotent: the same number again answers 204 and changes
     * nothing. The scanned folder is the last entry of the last batch, which says
     * `final`: the folders of the scan that were not reported are then removed,
     * and the batches 1 to `batch_no` must all have arrived (409 otherwise). Each
     * batch counts as a sign of life of the job, which expires after 5 minutes
     * without one. A batch that would take the index of the share past its ceiling
     * answers 422 `too_many_entries`.
     */
    #[Endpoint(operationId: 'satellite.jobs.index_batch')]
    #[PathParameter('job', 'The id of the job, as the claim answered it', type: 'integer', example: 42)]
    #[BodyParameter('batch_no', 'The number of the batch, counted from 1 without a gap', required: true, type: 'integer', example: 1)]
    #[BodyParameter('final', 'Whether this is the last batch of the scan', required: true, type: 'boolean', example: false)]
    #[BodyParameter('entries', 'The folders, at most 500; children before the folder that holds them', required: true, type: 'array', example: [['path' => 'Season 1', 'entry_count' => 10, 'child_folder_count' => 0, 'size_bytes' => 1048576, 'mtime' => 1767225600]])]
    #[ResponseDoc(404, 'No such job for this satellite')]
    #[ResponseDoc(409, 'The job is not an index scan, is not claimed, or batches are missing before the final one')]
    #[ResponseDoc(422, 'An entry is not valid or lies outside the scanned folder')]
    public function __invoke(Request $request, int $job, #[CurrentUser('sanctum')] Satellite $satellite): JsonResponse|Response
    {
        $valid = $request->validate([
            'batch_no' => ['required', 'integer', 'min:1', 'max:'.self::MAX_BATCH_NO],
            'final' => ['required', 'boolean'],
            'entries' => ['present', 'array', 'max:'.self::MAX_ENTRIES],
            'entries.*.path' => ['present', 'string', 'max:'.FolderIndexEntry::MAX_PATH_BYTES],
            'entries.*.entry_count' => ['required', 'integer', 'min:0'],
            'entries.*.child_folder_count' => ['required', 'integer', 'min:0'],
            'entries.*.size_bytes' => ['required', 'integer', 'min:0'],
            'entries.*.mtime' => ['required', 'integer', 'min:0'],
        ]);

        $found = SatelliteJob::query()->whereKey($job)->where('satellite_id', $satellite->getKey())->first();
        if ($found === null) {
            return response()->json(['message' => 'not_found'], 404);
        }

        try {
            $entries = array_map(static fn (array $entry) => FolderIndexEntry::fromArray($entry), array_values($valid['entries']));
        } catch (InvalidIndexEntry $invalid) {
            return response()->json(['message' => $invalid->getMessage()], 422);
        }

        try {
            // A refusal inside the transaction rolls it back, the row of the batch with it: the satellite may send it again.
            $this->db->transaction(function () use ($satellite, $job, $valid, $entries): void {
                // The token of the satellite still stands (ADR-0030).
                LiveSession::lockActor();
                $this->take($satellite, $job, (int) $valid['batch_no'], (bool) $valid['final'], $entries);
            });
        } catch (BatchRefused $refused) {
            return match ($refused->status) {
                404 => response()->json(['message' => $refused->getMessage()], 404),
                409 => response()->json(['message' => $refused->getMessage()], 409),
                default => response()->json(['message' => $refused->getMessage()], 422),
            };
        }

        return response()->noContent();
    }

    /**
     * @param  list<FolderIndexEntry>  $entries
     */
    private function take(Satellite $satellite, int $jobId, int $batchNo, bool $final, array $entries): void
    {
        // The satellite first, then its job: the order of a revocation (SatelliteRegistrar::revoke), so the two cannot
        // wait for each other.
        $locked = Satellite::query()->whereKey($satellite->getKey())->lockForUpdate()->first();
        if ($locked === null || $locked->revoked_at !== null) {
            throw new BatchRefused('not_found', 404);
        }

        /** @var SatelliteJob|null $job */
        $job = SatelliteJob::query()->whereKey($jobId)->where('satellite_id', $satellite->getKey())->lockForUpdate()->first();
        if ($job === null) {
            throw new BatchRefused('not_found', 404);
        }
        if ($job->type !== JobType::IndexScan || $job->status !== JobStatus::Claimed) {
            throw new BatchRefused('job_not_claimed', 409);
        }

        $share = $this->shareOf($job, $satellite);
        if ($share === null) {
            throw new BatchRefused('share_mismatch', 409);
        }
        $scope = trim((string) ($job->payload['path'] ?? ''), '/');

        $now = now();
        $first = $this->db->table('satellite_index_batches')->insertOrIgnore([
            'satellite_job_id' => $job->getKey(),
            'batch_no' => $batchNo,
            'final' => $final,
            // A string: the query builder would cut a date object to whole seconds, and the scan's start needs the microseconds.
            'received_at' => $now->format('Y-m-d H:i:s.uP'),
        ]);
        // The same batch again: it was taken, and taking it twice changes nothing.
        if ($first === 0) {
            return;
        }

        if ($final && ! $this->batchesComplete($job, $batchNo)) {
            throw new BatchRefused('missing_batches', 409);
        }

        $runStart = $this->db->table('satellite_index_batches')->where('satellite_job_id', $job->getKey())->min('received_at');

        try {
            $this->writer->apply($share, $entries, $scope, $final, Carbon::parse((string) $runStart));
        } catch (InvalidIndexEntry $outside) {
            throw new BatchRefused($outside->getMessage(), 422);
        }

        // What the batches before this one showed (IndexWriter::pastCeiling); when lost, the table is counted again.
        // Under the lock of the job, so two batches of it do not write it at once.
        $key = "index-ceiling:{$job->getKey()}";
        $known = $this->cache->get($key);
        $bound = is_int($known) ? $known : null;
        if ($this->writer->pastCeiling($share, $final, count($entries), $bound)) {
            throw new BatchRefused('too_many_entries', 422);
        }
        $this->cache->put($key, $bound, self::BOUND_SECONDS);

        // A scan can run longer than the 5 minutes a claimed job may be silent, and longer than a heartbeat interval.
        $this->db->table('satellite_jobs')->where('id', $job->getKey())->update(['claimed_at' => $now]);
        $this->db->table('satellites')->where('id', $satellite->getKey())->update(['last_seen_at' => $now]);
    }

    /** The satellite share the job is about: the satellite's own, under the root name the job names. */
    private function shareOf(SatelliteJob $job, Satellite $satellite): ?MediaShare
    {
        $id = $job->payload['share_id'] ?? null;
        if (! is_int($id)) {
            return null;
        }

        $share = MediaShare::query()->find($id);
        if ($share === null || $share->site_type !== SiteType::Satellite || (int) $share->satellite_id !== (int) $satellite->getKey() || $share->root_name !== ($job->payload['root'] ?? null)) {
            return null;
        }

        return $share;
    }

    /** Batches 1 to $last, every one of them. */
    private function batchesComplete(SatelliteJob $job, int $last): bool
    {
        return $this->db->table('satellite_index_batches')->where('satellite_job_id', $job->getKey())->where('batch_no', '<=', $last)->count() === $last
            && $this->db->table('satellite_index_batches')->where('satellite_job_id', $job->getKey())->where('batch_no', '>', $last)->doesntExist();
    }
}
