<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use App\Broadcasting\ConnectionTestProgress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Test all" of the status page: the run that exists at most once, where it is, and how it ended.
 *
 * A run is one cache entry, written by the request that starts it (`begin`, an atomic `add`: a second request finds it
 * and is refused) and rewritten by each step. The run is made of one job per connection (TestNextConnection) on the
 * queue of the mail worker, so a step is short and the worker serves the other jobs between two of them; nothing waits
 * behind a rescan of an hour. The entry is the lock and the progress at once, so the lock belongs to the run: it is
 * there from the click, whether the first step has begun or not, and it ends with the run.
 *
 * - `waiting`: queued, no step has begun. Kept for an hour at most; after half of that without a step the page is told
 *   the run did not start (`not_started`) and the lock is gone.
 * - `running`: a step has begun. Each step renews the entry; one that was not renewed for STALE_SECONDS (a worker
 *   that died) is ended as `cancelled`.
 *
 * The entry names the connection being tested by its slug, which every viewer of the status page sees anyway, and
 * numbers; no address, no key, no result. How a run ended is kept for RESULT_SECONDS as `{outcome, total, done}`.
 */
final class ConnectionTestRun
{
    public const KEY = 'connections:test-all:run';

    public const RESULT_KEY = 'connections:test-all:result';

    /** How long a run that has not begun is kept at most. */
    public const WAIT_SECONDS = 3600;

    /** After this long without a step the queue is taken to be gone, and the run did not start. */
    public const NOT_STARTED_AFTER = 1800;

    /** How long the entry of a running run lives without a step renewing it. */
    public const STEP_SECONDS = 600;

    /** A running run whose last step is older than this has lost its worker. */
    public const STALE_SECONDS = 180;

    /** How long the page is told how the last run ended. */
    public const RESULT_SECONDS = 600;

    /**
     * Starts a run over the connections `$ids`, in this order. Null when one exists: the caller starts nothing.
     *
     * @param  list<int>  $ids
     */
    public static function begin(array $ids): ?string
    {
        $id = Str::lower(Str::random(16));
        $record = ['id' => $id, 'ids' => $ids, 'total' => count($ids), 'done' => 0, 'current' => null, 'state' => 'waiting', 'at' => now()->getTimestamp()];
        Cache::forget(self::RESULT_KEY);

        return Cache::add(self::KEY, $record, self::WAIT_SECONDS) ? $id : null;
    }

    /**
     * The entry of the run as it is, or null. A run that has lost its worker or its queue is ended here, so every
     * reader sees the same end.
     *
     * @return array{id: string, ids: list<int>, total: int, done: int, current: string|null, state: string, at: int}|null
     */
    public static function record(): ?array
    {
        $record = Cache::get(self::KEY);
        if (! is_array($record) || ! is_string($record['id'] ?? null) || ! is_array($record['ids'] ?? null)) {
            return null;
        }
        $at = is_int($record['at'] ?? null) ? $record['at'] : 0;
        $state = ($record['state'] ?? null) === 'running' ? 'running' : 'waiting';
        $age = now()->getTimestamp() - $at;
        if (($state === 'running' && $age > self::STALE_SECONDS) || ($state === 'waiting' && $age > self::NOT_STARTED_AFTER)) {
            self::finish($record['id'], $state === 'running' ? 'cancelled' : 'not_started');

            return null;
        }

        return [
            'id' => $record['id'],
            'ids' => array_values(array_map('intval', $record['ids'])),
            'total' => (int) ($record['total'] ?? 0),
            'done' => (int) ($record['done'] ?? 0),
            'current' => is_string($record['current'] ?? null) ? $record['current'] : null,
            'state' => $state,
            'at' => $at,
        ];
    }

    /**
     * What the page shows of the run: whether it waits or runs, how far, and which connection is being tested.
     *
     * @return array{state: string, total: int, done: int, current: string|null}|null
     */
    public static function progress(): ?array
    {
        $record = self::record();

        return $record === null ? null : ['state' => $record['state'], 'total' => $record['total'], 'done' => $record['done'], 'current' => $record['current']];
    }

    /**
     * A step begins: `$done` connections are tested, `$current` is next. False when the run `$id` is not the run that
     * exists (it was ended): the job does nothing then.
     */
    public static function step(string $id, int $done, ?string $current): bool
    {
        $record = Cache::get(self::KEY);
        if (! is_array($record) || ($record['id'] ?? null) !== $id) {
            return false;
        }
        Cache::put(self::KEY, [...$record, 'state' => 'running', 'done' => $done, 'current' => $current, 'at' => now()->getTimestamp()], self::STEP_SECONDS);

        return true;
    }

    /** The run `$id` ends as `done`, `cancelled` or `not_started`; the page is told how. Another run is left alone. */
    public static function finish(string $id, string $outcome): void
    {
        $record = Cache::get(self::KEY);
        if (! is_array($record) || ($record['id'] ?? null) !== $id) {
            return;
        }
        Cache::put(self::RESULT_KEY, ['outcome' => $outcome, 'total' => (int) ($record['total'] ?? 0), 'done' => (int) ($record['done'] ?? 0)], self::RESULT_SECONDS);
        Cache::forget(self::KEY);
    }

    /** The run `$id` never began (it could not be queued): no result, only the lock gone. */
    public static function abandon(string $id): void
    {
        $record = Cache::get(self::KEY);
        if (is_array($record) && ($record['id'] ?? null) === $id) {
            Cache::forget(self::KEY);
        }
    }

    /**
     * How the last run ended, while the page is still to be told.
     *
     * @return array{outcome: string, total: int, done: int}|null
     */
    public static function result(): ?array
    {
        self::record();
        $result = Cache::get(self::RESULT_KEY);
        if (! is_array($result) || ! is_string($result['outcome'] ?? null)) {
            return null;
        }

        return ['outcome' => $result['outcome'], 'total' => (int) ($result['total'] ?? 0), 'done' => (int) ($result['done'] ?? 0)];
    }

    /** Tells the open pages where the run is. The live server being down changes nothing: the pages ask by themselves. */
    public static function announce(int $done, int $total): void
    {
        try {
            event(new ConnectionTestProgress($done, $total));
        } catch (Throwable $e) {
            Log::notice('Testing all connections: the progress was not announced.', ['exception' => $e::class]);
        }
    }
}
