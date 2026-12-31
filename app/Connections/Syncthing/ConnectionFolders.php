<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Syncthing;

use App\Connections\Connection;
use App\Connections\ConnectionAddress;
use App\Connections\ConnectionKind;
use App\Connections\InvalidConnectionAddress;
use App\Connections\ProbeResult;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJob;
use App\Satellites\SatelliteJobs;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * The folders of a stored Syncthing connection (P14), from this server or, for a connection behind a satellite, by
 * the job `syncthing_folders` (the satellite holds the key; the job names the address only). Nothing is written: the
 * answer is not kept, the connection's status is not touched. Same shape as SyncthingFolderReader::read().
 */
final class ConnectionFolders
{
    /**
     * Seconds a job may be open before it counts as not answered. A satellite fetches jobs every 5 seconds and its
     * read takes up to 15 s for the status calls plus the list. Nothing waits this long: the page asks again.
     */
    public const SATELLITE_WAIT = 40;

    /** Seconds an answer of a satellite is kept: looking at the page again does not make a job each time. */
    public const TTL = 30;

    private const CACHE_PREFIX = 'syncthing-folders:';

    public function __construct(
        private readonly SyncthingFolderReader $reader,
        private readonly SatelliteJobs $jobs,
    ) {}

    /** @return array<string, mixed> */
    public function of(Connection $connection): array
    {
        if ($connection->kind !== ConnectionKind::Syncthing) {
            throw new LogicException('Only a Syncthing connection has folders.');
        }
        if ($connection->via_satellite_id !== null) {
            return $this->throughSatellite($connection);
        }
        try {
            $key = $connection->api_key;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws on read)
            $key = null;
        }

        return $this->reader->read($connection->base_url, $key);
    }

    /** @return array<string, mixed> */
    private function throughSatellite(Connection $connection): array
    {
        $satellite = Satellite::query()->find($connection->via_satellite_id);
        if ($satellite === null || $satellite->isBlocked()) {
            return ['ok' => false, 'error_class' => 'satellite_failed'];
        }
        try {
            $base = ConnectionAddress::parse($connection->base_url);
        } catch (InvalidConnectionAddress) {
            return ['ok' => false, 'error_class' => 'invalid_address'];
        }

        // Keyed by what the answer is about: a saved connection that now names another satellite or address has none.
        $key = self::CACHE_PREFIX.$connection->getKey().':'.$satellite->getKey().':'.hash('sha256', $base);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        // One lookup at a time per connection: two page views at once make one job, not two. Whoever does not get
        // the lock tells the page to ask again in a moment.
        $lock = Cache::lock($key.':lock', 10);
        if (! $lock->get()) {
            return ['pending' => true];
        }

        try {
            $answer = $this->lookup($connection, $satellite, $base);
        } finally {
            $lock->release();
        }
        if ($answer !== ['pending' => true]) {
            // A terminal answer, failures too, is kept for TTL seconds: looking again does not make a job each time.
            Cache::put($key, $answer, self::TTL);
        }

        return $answer;
    }

    /**
     * The state of the job of this connection, never waiting for it: the page asks again while it is open.
     *
     * @return array<string, mixed>
     */
    private function lookup(Connection $connection, Satellite $satellite, string $base): array
    {
        /** @var SatelliteJob|null $job */
        $job = SatelliteJob::query()
            ->where('satellite_id', $satellite->getKey())
            ->where('type', JobType::SyncthingFolders->value)
            ->where('payload->connection', $connection->getKey())
            ->where('payload->base_url', $base)
            ->where('created_at', '>', now()->subSeconds(self::SATELLITE_WAIT * 3))
            ->orderByDesc('id')
            ->first();

        $stale = $job !== null && $job->status->isFinal() && ($job->finished_at === null || $job->finished_at->lt(now()->subSeconds(self::TTL)));
        if ($job === null || $stale || ($job->status === JobStatus::Done && $job->result === null)) {
            $this->jobs->enqueue($satellite, JobType::SyncthingFolders, ['base_url' => $base, 'connection' => $connection->getKey()]);

            // The job of a satellite that cannot run it is final at once: the next look reads it.
            return ['pending' => true];
        }

        return match ($job->status) {
            JobStatus::Queued, JobStatus::Claimed => $job->created_at?->lt(now()->subSeconds(self::SATELLITE_WAIT)) && $this->jobs->expire($job)
                ? ['ok' => false, 'error_class' => 'satellite_timeout']
                : ['pending' => true],
            JobStatus::Done => $this->consume($job),
            JobStatus::Failed => ['ok' => false, 'error_class' => ($job->result['error'] ?? null) === 'unsupported' ? 'satellite_unsupported' : 'satellite_failed'],
            default => ['ok' => false, 'error_class' => 'satellite_timeout'],
        };
    }

    /**
     * Reads the result of a finished job into the fixed shape and drops it from the job: the folders are held
     * in the cache for TTL seconds only (expired rows are deleted every minute, App\Support\ExpiredCacheRows).
     *
     * @return array<string, mixed>
     */
    private function consume(SatelliteJob $job): array
    {
        $answer = $this->checked($job->result);
        $job->forceFill(['result' => null])->save();

        return $answer;
    }

    /**
     * What a satellite sent is read again into the fixed shape: it is not trusted to have kept to it.
     *
     * @param  array<mixed>|null  $result
     * @return array<string, mixed>
     */
    private function checked(?array $result): array
    {
        if (! is_array($result)) {
            return ['ok' => false, 'error_class' => 'satellite_bad_result'];
        }
        if (($result['ok'] ?? null) === false) {
            $class = $result['error_class'] ?? null;

            return ['ok' => false, 'error_class' => is_string($class) && in_array($class, ProbeResult::ERROR_CLASSES, true) ? $class : 'satellite_bad_result'];
        }
        $folders = $result['folders'] ?? null;
        if (($result['ok'] ?? null) !== true || ! is_array($folders) || ! array_is_list($folders) || count($folders) > SyncthingFolderReader::MAX_FOLDERS) {
            return ['ok' => false, 'error_class' => 'satellite_bad_result'];
        }

        $clean = [];
        $seen = [];
        $skipped = is_int($result['skipped'] ?? null) && $result['skipped'] >= 0 ? min($result['skipped'], SyncthingFolderReader::MAX_FOLDERS) : 0;
        foreach ($folders as $f) {
            if (is_array($f) && SyncthingFolderReader::tooLong($f['id'] ?? null)) {
                $skipped++;

                continue;
            }
            $id = is_array($f) ? SyncthingFolderReader::clean($f['id'] ?? null) : null;
            if ($id === null || ! is_string($f['label'] ?? null) || ! is_string($f['state'] ?? null)
                || ! in_array($f['state'], SyncthingFolderReader::STATES, true)) {
                return ['ok' => false, 'error_class' => 'satellite_bad_result'];
            }
            // The same ID twice would be one row twice (and a key twice on the page): the first one counts.
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $clean[] = [
                'id' => $id,
                'label' => SyncthingFolderReader::clean($f['label']) ?? $id,
                'type' => is_string($f['type'] ?? null) && in_array($f['type'], ['sendreceive', 'sendonly', 'receiveonly', 'receiveencrypted'], true) ? $f['type'] : 'sendreceive',
                'paused' => ($f['paused'] ?? false) === true,
                'state' => $f['state'],
                'problem' => ($f['problem'] ?? false) === true,
                'need_bytes' => is_int($f['need_bytes'] ?? null) && $f['need_bytes'] >= 0 ? $f['need_bytes'] : null,
                'pull_errors' => is_int($f['pull_errors'] ?? null) && $f['pull_errors'] >= 0 ? $f['pull_errors'] : null,
            ];
        }

        return ['ok' => true, 'folders' => $clean, 'partial' => ($result['partial'] ?? false) === true, 'truncated' => ($result['truncated'] ?? false) === true, 'skipped' => $skipped];
    }
}
