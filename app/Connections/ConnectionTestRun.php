<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use App\Broadcasting\ConnectionTestProgress;
use App\Broadcasting\ConnectionTestStepStarted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    /** The run whose step announcements are left out because the live server did not answer once. */
    public const MUTED_KEY = 'connections:test-all:muted';

    /**
     * The entry outlives STEP_SECONDS by this much, so that a run which reaches STEP_SECONDS is ended by `record()`
     * (as `cancelled`, with a result the page shows) and not dropped by the cache without a word.
     */
    public const ENTRY_GRACE_SECONDS = 300;

    /** How long a run that has not begun is kept at most. */
    public const WAIT_SECONDS = 3600;

    /** After this long without a step the queue is taken to be gone, and the run did not start. */
    public const NOT_STARTED_AFTER = 1800;

    /** How long the entry lives without a step renewing it: the longest a run is waited for in a queue that is behind. */
    public const STEP_SECONDS = 3000;

    /**
     * A running run whose last step is older than this, and whose next step is no longer in the queue, has lost its
     * worker. A step that is still queued is waited for (a big mail dispatch can hold the queue for minutes), up to
     * STEP_SECONDS.
     */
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
        // A run that was given up (the page would show it as over) must not keep the next one out: end it first, by the
        // rule the page uses.
        self::record();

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
        $limit = $state === 'running' ? self::STALE_SECONDS : self::NOT_STARTED_AFTER;
        if ($age > self::STEP_SECONDS || ($age > $limit && ! self::queued($record['id']))) {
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
     * Whether a step of the run `$id` is still in the queue (not yet done, not failed). Only the database queue can be
     * asked; for any other driver the answer is no, and the time limits alone decide.
     */
    private static function queued(string $id): bool
    {
        if (config('queue.default') !== 'database') {
            return false;
        }

        try {
            // The queue may live on its own database connection (DB_QUEUE_CONNECTION); null means the default one.
            $connection = config('queue.connections.database.connection');

            return DB::connection(is_string($connection) && $connection !== '' ? $connection : null)
                ->table((string) config('queue.connections.database.table', 'jobs'))->where('payload', 'like', '%'.$id.'%')->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * What the page shows of the run: whether it waits or runs, how far, and which connection is being tested.
     *
     * `pending` names (by slug) the connections whose test has not begun: the rows the page marks "Pending". The run
     * knows its order, so this is the rest of the list, a few bytes.
     *
     * @return array{state: string, total: int, done: int, current: string|null, pending: list<string>}|null
     */
    public static function progress(): ?array
    {
        $record = self::record();
        if ($record === null) {
            return null;
        }

        $rest = array_slice($record['ids'], $record['current'] === null ? $record['done'] : $record['done'] + 1);
        $slugs = $rest === [] ? collect() : Connection::query()->whereIn('id', $rest)->pluck('slug', 'id');

        return [
            'state' => $record['state'],
            'total' => $record['total'],
            'done' => $record['done'],
            'current' => $record['current'],
            'pending' => array_values(array_filter(array_map(fn (int $id): ?string => $slugs[$id] ?? null, $rest))),
        ];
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
        Cache::put(self::KEY, [...$record, 'state' => 'running', 'done' => $done, 'current' => $current, 'at' => now()->getTimestamp()], self::STEP_SECONDS + self::ENTRY_GRACE_SECONDS);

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

    /**
     * The step `$index` of the run `$id` begins: tells the open pages at once, from the step (the queue would serve the
     * announcement after the step). A live server that does not answer costs one second (config/broadcasting.php);
     * after the first failure the run sends no more of these, so a silent Reverb does not lengthen every step.
     */
    public static function announceStep(string $id, int $done, int $total): void
    {
        if (Cache::get(self::MUTED_KEY) === $id) {
            return;
        }

        try {
            event(new ConnectionTestStepStarted($done, $total));
        } catch (Throwable $e) {
            Cache::put(self::MUTED_KEY, $id, self::STEP_SECONDS + self::ENTRY_GRACE_SECONDS);
            Log::notice('Testing all connections: the progress was not announced.', ['exception' => $e::class]);
        }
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
