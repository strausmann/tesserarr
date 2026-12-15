<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use App\MediaShares\MediaShare;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Ordner neu einlesen" (task 21): reads one folder of a media share and
 * everything below it again, in full, in the queue worker. The button of the
 * level browser queues it and answers at once; a scan of a large folder, or of
 * a share behind a satellite, takes longer than a web request may.
 *
 * - The path is checked before the job is queued (the controller) and again
 *   here: a job in the queue is input like any other.
 * - At most one rescan per share is queued or running: the controller takes
 *   `lockKey()` as an owned lock before it queues and hands the owner to the
 *   job, which gives back that lock, and only that one, when it ends, however
 *   it ends. A job whose lock has run out must not free the lock of a newer
 *   request. A scan the runner refuses because another runs is no failure.
 * - One try: a second run would only meet the lock of the first.
 * - Its own connection and queue (`rescans`, `retry_after` longer than the
 *   timeout): a rescan may run over an hour and must not hold back mail.
 */
final class RescanFolder implements ShouldQueue
{
    use Queueable;

    /** How long a queued or running rescan holds the share, at most (the runner takes over a dead scan after the same time). */
    public const LOCK_SECONDS = IndexRunner::STALE_AFTER_SECONDS;

    public int $tries = 1;

    public int $timeout = IndexRunner::SATELLITE_TIMEOUT_SECONDS + 600;

    public const CONNECTION = 'rescans';

    public function __construct(public readonly int $shareId, public readonly string $path, public readonly string $lockOwner = '')
    {
        $this->onConnection(self::CONNECTION)->onQueue('rescans');
    }

    public static function lockKey(int $shareId): string
    {
        return 'rescan-folder:'.$shareId;
    }

    /**
     * @throws InvalidIndexEntry when the path is not clean
     */
    public function handle(IndexRunner $runner): void
    {
        try {
            FolderIndexEntry::assertCleanPath($this->path);
            $share = MediaShare::query()->find($this->shareId);
            if ($share === null) {
                return;
            }
            $known = $this->path === '' || FolderIndex::query()->where('media_share_id', $share->id)->where('path', $this->path)->exists();
            if (! $known) {
                return;
            }

            try {
                $runner->run($share, ScanMode::Full, $this->path);
            } catch (ScanAlreadyRunning) {
                // Another scan holds the share (the schedule, the command): it reads the folder as well or soon.
            }
        } finally {
            $this->releaseLock();
        }
    }

    public function failed(Throwable $failure): void
    {
        $this->releaseLock();
    }

    /** Gives back the lock this job was started with; a lock of someone else stays. */
    private function releaseLock(): void
    {
        if ($this->lockOwner !== '') {
            Cache::restoreLock(self::lockKey($this->shareId), $this->lockOwner)->release();
        }
    }
}
