<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * "Test all" of the status page: the lock that lets one run exist at a time, and the progress the page shows.
 *
 * The controller takes the lock as an owned lock before it queues the job and hands the owner to the job, which gives
 * it back, and only that one, when it ends however it ends (the pattern of RescanFolder). A job whose lock has run out
 * must not free the lock of a newer run. The progress is a small cache entry the job rewrites after each connection;
 * it names the connection being tested by its slug, which every viewer of the status page sees anyway, and nothing
 * else: no address, no key, no result.
 */
final class ConnectionTestRun
{
    public const LOCK_KEY = 'connections:test-all';

    public const PROGRESS_KEY = 'connections:test-all:progress';

    /** How long a queued or running test of everything holds the lock, at most. The job stops starting tests earlier. */
    public const LOCK_SECONDS = 600;

    /** The job takes no new connection after this many seconds, so that it ends before the lock runs out. */
    public const BUDGET_SECONDS = 540;

    public static function lock(): Lock
    {
        return Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);
    }

    /** Whether the lock is still held by the run that has this owner (it expires, and a newer run takes it). */
    public static function holds(string $owner): bool
    {
        $lock = self::restoreLock($owner);

        return $lock instanceof \Illuminate\Cache\Lock && $lock->isOwnedByCurrentProcess();
    }

    public static function restoreLock(string $owner): Lock
    {
        return Cache::restoreLock(self::LOCK_KEY, $owner);
    }

    /**
     * Where the run is, or null when none is running.
     *
     * @return array{total: int, done: int, current: string|null}|null
     */
    public static function progress(): ?array
    {
        $progress = Cache::get(self::PROGRESS_KEY);
        if (! is_array($progress) || ! is_int($progress['total'] ?? null) || ! is_int($progress['done'] ?? null)) {
            return null;
        }

        return ['total' => $progress['total'], 'done' => $progress['done'], 'current' => is_string($progress['current'] ?? null) ? $progress['current'] : null];
    }

    public static function remember(int $total, int $done, ?string $current): void
    {
        Cache::put(self::PROGRESS_KEY, ['total' => $total, 'done' => $done, 'current' => $current], self::LOCK_SECONDS);
    }

    public static function forget(): void
    {
        Cache::forget(self::PROGRESS_KEY);
    }
}
