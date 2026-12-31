<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Broadcasting\SatelliteJobFinished;
use App\Concurrency\ConcurrencyBarrier;
use App\Connections\Syncthing\ConnectionFolders;
use App\Mfa\LiveSession;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * The life of a satellite job (task 18): queued by the central instance,
 * claimed by exactly one fetch of its own satellite, finished by the
 * satellite's result, or expired.
 *
 * - Every end of a job is in the audit log, in the same transaction as the
 *   change: a result (`done` or `failed`), a job the satellite cannot run
 *   (`failed: unsupported`, `failed: revoked`) and an expiry. The entry names
 *   the job, its type and its status, never its payload or result.
 * - The job id is the idempotency key of a result: the same status for a job
 *   that is final already is accepted and changes nothing; another status is a
 *   conflict, and another satellite's job does not exist for the caller.
 */
final class SatelliteJobs
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ConnectionInterface $db,
        private readonly ConcurrencyBarrier $barrier,
    ) {}

    /**
     * Queues a job. A satellite that did not name the type in its last
     * heartbeat's capabilities (or has never sent one), or that is revoked,
     * gets none: the job is made as `failed` with `unsupported` or `revoked`.
     *
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(Satellite $satellite, JobType $type, array $payload): SatelliteJob
    {
        return $this->db->transaction(function () use ($satellite, $type, $payload): SatelliteJob {
            // A job makes a satellite act for whoever asked: a probe of a typed address carries its own key there.
            LiveSession::lockActor();
            $refusal = match (true) {
                $satellite->isBlocked() => 'revoked',
                ! in_array($type->value, $satellite->capabilities, true) => 'unsupported',
                default => null,
            };

            $job = SatelliteJob::query()->create([
                'satellite_id' => $satellite->getKey(),
                'type' => $type,
                'payload' => $payload,
                'status' => $refusal === null ? JobStatus::Queued : JobStatus::Failed,
                'result' => $refusal === null ? null : ['error' => $refusal],
                'finished_at' => $refusal === null ? null : now(),
            ]);

            if ($refusal !== null) {
                $this->recordEnd($job, $satellite);
            }

            return $job;
        }, 3);
    }

    /**
     * The oldest queued job of this satellite, now claimed by it; null when
     * there is none. FOR UPDATE SKIP LOCKED: two fetches never get the same job.
     * Fetches of one satellite wait for each other at its row (LiveSession),
     * also behind a batch of a scan that is being stored.
     */
    public function claim(Satellite $satellite): ?SatelliteJob
    {
        return $this->db->transaction(function () use ($satellite): ?SatelliteJob {
            // A satellite revoked while it asked gets no job.
            LiveSession::lockActor();
            $this->barrier->reached('satellite.claim');

            /** @var SatelliteJob|null $job */
            $job = SatelliteJob::query()
                ->where('satellite_id', $satellite->getKey())
                ->where('status', JobStatus::Queued->value)
                ->orderBy('id')
                ->lock('for update skip locked')
                ->first();

            $job?->forceFill(['status' => JobStatus::Claimed, 'claimed_at' => now()])->save();

            return $job;
        }, 3);
    }

    /**
     * Takes a result for a claimed job of $satellite. Returns false when the
     * job was final with this very status already (a repeated result: nothing
     * changes), true when it recorded the result.
     *
     * @param  array<string, mixed>|null  $result
     *
     * @throws ResultRefused
     */
    public function finish(Satellite $satellite, int $jobId, JobStatus $status, ?array $result): bool
    {
        if ($status !== JobStatus::Done && $status !== JobStatus::Failed) {
            throw new ResultRefused(ResultRefused::CONFLICT);
        }

        return $this->db->transaction(function () use ($satellite, $jobId, $status, $result): bool {
            LiveSession::lockActor();
            /** @var SatelliteJob|null $job */
            $job = SatelliteJob::query()
                ->whereKey($jobId)
                ->where('satellite_id', $satellite->getKey())
                ->lockForUpdate()
                ->first();

            if ($job === null) {
                throw new ResultRefused(ResultRefused::NOT_FOUND);
            }

            if ($job->status === $status) {
                return false;
            }
            if ($job->status !== JobStatus::Claimed) {
                throw new ResultRefused(ResultRefused::CONFLICT);
            }

            $job->forceFill(['status' => $status, 'result' => $result, 'finished_at' => now()])->save();
            $this->recordEnd($job, $satellite);

            return true;
        }, 3);
    }

    /**
     * Ends a job that is still queued or claimed with `expired` (the caller
     * stopped waiting). Returns whether it did; a result that arrived first wins.
     */
    public function expire(SatelliteJob $job, string $reason = 'timeout'): bool
    {
        return $this->db->transaction(function () use ($job, $reason): bool {
            /** @var SatelliteJob|null $locked */
            $locked = SatelliteJob::query()->whereKey($job->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status->isFinal()) {
                return false;
            }

            $locked->forceFill(['status' => JobStatus::Expired, 'result' => ['error' => $reason], 'finished_at' => now()])->save();
            $this->recordEnd($locked, null);

            return true;
        }, 3);
    }

    /**
     * Expires every claimed job that has had no result for 5 minutes, of one
     * satellite or of all. Returns how many.
     */
    public function expireStale(?Satellite $satellite = null, ?CarbonInterface $now = null): int
    {
        $cutoff = ($now ?? now())->subSeconds(Protocol::CLAIM_TIMEOUT_SECONDS);

        return $this->db->transaction(function () use ($satellite, $cutoff): int {
            $stale = SatelliteJob::query()
                ->where('status', JobStatus::Claimed->value)
                ->where('claimed_at', '<=', $cutoff)
                ->when($satellite !== null, fn ($query) => $query->where('satellite_id', $satellite?->getKey()))
                ->orderBy('id')
                ->lock('for update skip locked')
                ->get();

            foreach ($stale as $job) {
                $job->forceFill(['status' => JobStatus::Expired, 'result' => ['error' => 'no_result'], 'finished_at' => now()])->save();
                $this->recordEnd($job, null);
            }

            return $stale->count();
        }, 3);
    }

    /**
     * Drops the folders a satellite answered with when no page came back to read them (a page that reads them drops
     * them itself, ConnectionFolders): folder names are not kept in the table of jobs. Returns how many.
     */
    public function dropUnreadFolders(): int
    {
        return SatelliteJob::query()
            ->where('type', JobType::SyncthingFolders->value)
            ->where('status', JobStatus::Done->value)
            ->whereNotNull('result')
            ->where('finished_at', '<', now()->subSeconds(ConnectionFolders::TTL))
            ->update(['result' => null]);
    }

    /**
     * Gives up every job of a revoked satellite that is not final. Called
     * inside the revocation's transaction. Returns how many.
     */
    public function expireOpenJobs(Satellite $satellite): int
    {
        $open = SatelliteJob::query()
            ->where('satellite_id', $satellite->getKey())
            ->whereIn('status', [JobStatus::Queued->value, JobStatus::Claimed->value])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($open as $job) {
            $job->forceFill(['status' => JobStatus::Expired, 'result' => ['error' => 'revoked'], 'finished_at' => now()])->save();
            $this->recordEnd($job, $satellite);
        }

        return $open->count();
    }

    private function recordEnd(SatelliteJob $job, ?Satellite $satellite): void
    {
        $owner = $satellite ?? Satellite::query()->find($job->satellite_id);

        $this->audit->record(
            AuditAction::SatelliteJobFinished,
            Actor::satellite((int) $job->satellite_id, $owner->name ?? '#'.$job->satellite_id),
            $job,
            ['type' => $job->type->value, 'status' => $job->status->value],
        );

        // After the commit, to the satellites page (task 22): ids, type and status only.
        event(new SatelliteJobFinished((int) $job->satellite_id, (int) $job->getKey(), $job->type->value, $job->status->value));
    }
}
