<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

use App\Indexing\FolderIndexEntry;
use Closure;

/**
 * Sends the folders of one scan to the central instance in batches (task 18a):
 * at most 500 entries and at most about 800 KB of JSON each, so a batch stays
 * below the 1 MiB the route takes. Batches are numbered from 1 without a gap.
 * A batch the central instance did not answer is sent again with the same
 * number (it takes a number once), after 1, 2 and 4 seconds; a refusal (4xx)
 * ends the scan, there is nothing a second try could change.
 *
 * add() sends the pending batch BEFORE it takes the new entry, so the entry
 * that comes last (the scanned folder) is always in the final batch.
 */
final class IndexUplink
{
    public const MAX_ENTRIES = 500;

    public const MAX_BYTES = 800_000;

    private const RETRY_WAITS = [1, 2, 4];

    /** What the central instance may name as the reason of a refusal. */
    private const REASONS = ['too_many_entries'];

    /** The longest a Retry-After makes the uplink wait; the job expires after 5 minutes without a sign. */
    public const MAX_RETRY_AFTER = 120;

    /** A batch, empty if need be, at least this often while a scan runs: the sign of life of the job. */
    public const SIGN_OF_LIFE_SECONDS = 60;

    /** @var list<array{path: string, entry_count: int, child_folder_count: int, size_bytes: int, mtime: int}> */
    private array $pending = [];

    private int $pendingBytes = 0;

    private int $batchNo = 0;

    private int $folders = 0;

    private int $lastSent;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /**
     * @param  (Closure(int): void)|null  $sleep  waits that many seconds; null really sleeps
     * @param  (Closure(): void)|null  $alive  called after every batch the central instance took
     * @param  (Closure(): int)|null  $clock  the time in seconds; null is time()
     */
    public function __construct(
        private readonly CentralClient $central,
        private readonly int $jobId,
        ?Closure $sleep = null,
        private readonly ?Closure $alive = null,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->lastSent = ($this->clock)();
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** @throws UplinkFailed */
    public function add(FolderIndexEntry $entry): void
    {
        $wire = $entry->toArray();
        $bytes = strlen((string) json_encode($wire)) + 1;

        if ($this->pending !== [] && (count($this->pending) >= self::MAX_ENTRIES || $this->pendingBytes + $bytes > self::MAX_BYTES)) {
            $this->flush(false);
        }

        $this->pending[] = $wire;
        $this->pendingBytes += $bytes;
        $this->folders++;
    }

    /**
     * Called while a long listing goes on and no entry comes: sends the pending
     * entries (none, if need be) once SIGN_OF_LIFE_SECONDS have passed since the
     * last batch, so the job does not expire for want of a sign.
     *
     * @throws UplinkFailed
     */
    public function tick(): void
    {
        if (($this->clock)() - $this->lastSent >= self::SIGN_OF_LIFE_SECONDS) {
            $this->flush(false);
        }
    }

    /**
     * Sends what is left as the final batch.
     *
     * @return int how many folders were sent in all
     *
     * @throws UplinkFailed
     */
    public function finish(): int
    {
        $this->flush(true);

        return $this->folders;
    }

    public function batches(): int
    {
        return $this->batchNo;
    }

    /** @throws UplinkFailed */
    private function flush(bool $final): void
    {
        $batchNo = ++$this->batchNo;
        $status = 0;
        $retryAfter = null;

        foreach ([0, ...self::RETRY_WAITS] as $wait) {
            if ($wait > 0) {
                // A throttled answer names how long to wait; honour it (up to a limit), never wait less than planned.
                ($this->sleep)($retryAfter !== null ? max($wait, min($retryAfter, self::MAX_RETRY_AFTER)) : $wait);
            }

            $reply = $this->central->indexBatch($this->jobId, $batchNo, $this->pending, $final);
            $status = $reply->status;
            $retryAfter = $reply->status === 429 ? $reply->retryAfter : null;
            if ($reply->successful()) {
                $this->pending = [];
                $this->pendingBytes = 0;
                $this->lastSent = ($this->clock)();
                if ($this->alive !== null) {
                    ($this->alive)();
                }

                return;
            }

            // 5xx, 429 and no answer are worth another try; the rest is an answer.
            if ($reply->status !== 0 && $reply->status !== 429 && $reply->status < 500) {
                // The reason of a refusal is taken over only when it is one of REASONS.
                $reason = $reply->json['message'] ?? null;

                throw new UplinkFailed(is_string($reason) && in_array($reason, self::REASONS, true) ? $reason : 'central_refused', $reply->status);
            }
        }

        throw new UplinkFailed('central_unavailable', $status);
    }
}
