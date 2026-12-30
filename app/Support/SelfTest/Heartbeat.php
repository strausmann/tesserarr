<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest;

use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * The marks the worker and the scheduler leave in the cache, so the self-test
 * can say they run (task 23). The scheduler writes one every minute (a task of
 * routes/console.php); a worker writes one whenever it loops, at most every 30
 * seconds, under the name of the queue connection it serves.
 *
 * The mark is a Unix time. Nothing else is stored: no host name, no process id.
 */
final class Heartbeat
{
    /** Older than this (seconds) and the process counts as gone. */
    public const STALE_AFTER = 120;

    /** A worker loops every second or so; one mark in this many seconds is enough. */
    public const WORKER_INTERVAL = 30;

    public function __construct(private readonly Cache $cache) {}

    public function beat(string $name): void
    {
        $this->cache->put(self::key($name), now()->getTimestamp(), 86400);
    }

    /**
     * Called on each loop of a queue worker; writes at most every WORKER_INTERVAL seconds. The pause is kept in the
     * cache (an atomic add that fails while the pause lasts), not in this object: a worker process holds one
     * object for its whole life, and state kept there is the kind that outlives what it was set for.
     */
    public function beatWorker(string $connection): void
    {
        $name = self::workerName($connection);
        if (! $this->cache->add(self::key($name.'.pause'), 1, self::WORKER_INTERVAL)) {
            return;
        }
        $this->beat($name);
    }

    /** Seconds since the last mark of $name, or null when there never was one. */
    public function age(string $name): ?int
    {
        $at = $this->cache->get(self::key($name));

        return is_int($at) ? max(0, now()->getTimestamp() - $at) : null;
    }

    /** The moment (Unix time) of the last mark of $name, or null when there is none. */
    public function lastAt(string $name): ?int
    {
        $at = $this->cache->get(self::key($name));

        return is_int($at) ? $at : null;
    }

    public static function workerName(string $connection): string
    {
        return 'worker.'.$connection;
    }

    private static function key(string $name): string
    {
        return 'tesserarr.heartbeat.'.$name;
    }
}
