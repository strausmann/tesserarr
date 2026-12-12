<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Process\InvokedProcessPool;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Pest\TestSuite;

/**
 * Forces a race window between child processes.
 *
 * The parent takes a PostgreSQL advisory lock on its own connection, starts
 * the children (`php artisan tesserarr:test:race …`) without waiting for
 * them, and polls pg_locks until $n children block on that lock at the named
 * barrier point. Then it releases the lock, so all of them continue at the
 * same moment, and collects their results.
 *
 * Concurrency::run() cannot be used here: it only returns after every child
 * has finished (ProcessDriver: ->start()->wait()), so the parent could never
 * release the lock the children wait for.
 */
final class AdvisoryBarrier
{
    /**
     * How long the parent waits for every child at the barrier. Generous: a
     * child boots the whole framework, and on a loaded CI runner or a laptop
     * with other builds that took more than the earlier 10 s (task review I2).
     */
    public const TIMEOUT_SECONDS = 60.0;

    private const CONNECTION = 'advisory_barrier';

    /** Attempts with fresh children when every child is still booting at the timeout. */
    public const ATTEMPTS = 2;

    /**
     * Releases $n children at the same moment at their barrier point.
     *
     * Three outcomes, kept apart so a slow machine is never read as a defect
     * and a defect never as a slow machine:
     *
     * - all $n children wait at the barrier: released, their results returned;
     * - a child ends before it reached the barrier: RaceChildFailed, red,
     *   with what the child printed (a scenario or a setup that fails);
     * - the timeout passes while the children still run (not one ended): the
     *   machine is too slow. Tried again with fresh children; when that times
     *   out too, the test is skipped with the boot times as its reason, never
     *   reported as a result of the race.
     *
     * The assertions about the outcome stay with the test and are never
     * weakened here.
     *
     * @param  list<array{point: string, scenario: string, args?: list<string>, env?: array<string, string>}>|Closure(int): array{point: string, scenario: string, args?: list<string>, env?: array<string, string>}  $tasks  one entry per child; a closure is called for 0 … $n-1
     * @param  int|null  $key  advisory lock key; defaults to crc32 of the running test's name so parallel tests never count each other's waiters
     * @return list<array{exit: int|null, ok: bool, result: mixed, error: string|null, output: string}>
     *
     * @throws RaceChildFailed when a child ends before it reached the barrier
     * @throws RaceTimedOut when $attempts is spent and skipping is off (BarrierBindingTest)
     */
    public static function race(int $n, array|Closure $tasks, ?int $key = null, float $timeout = self::TIMEOUT_SECONDS, int $attempts = self::ATTEMPTS, bool $skipWhenSlow = true): array
    {
        $specs = $tasks instanceof Closure ? array_map($tasks, range(0, $n - 1)) : array_values($tasks);
        $key ??= crc32(TestSuite::getInstance()->test->name());
        $slow = [];

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $outcome = self::attempt($n, $specs, $key, $timeout);
            if (is_array($outcome)) {
                return $outcome;
            }
            $slow[] = "attempt {$attempt}: {$outcome}";
        }

        $reason = sprintf('the children did not reach the barrier within %.0f s in %d attempts: machine under load (%s)', $timeout, $attempts, implode('; ', $slow));
        if ($skipWhenSlow) {
            TestSuite::getInstance()->test->markTestSkipped($reason);
        }

        throw new RaceTimedOut($reason);
    }

    /**
     * One attempt: the results, or the description of a timeout while every
     * child was still running.
     *
     * @param  list<array{point: string, scenario: string, args?: list<string>, env?: array<string, string>}>  $specs
     * @return list<array{exit: int|null, ok: bool, result: mixed, error: string|null, output: string}>|string
     */
    private static function attempt(int $n, array $specs, int $key, float $timeout): array|string
    {
        $lock = self::lockConnection();
        $lock->select('select pg_advisory_lock(?)', [$key]);

        $waiting = 0;
        $timedOut = false;
        $ended = false;
        $started = microtime(true);

        try {
            $pool = self::start($specs, $key);
            $deadline = $started + $timeout;

            while (($waiting = self::waiters($lock, $key)) < $n) {
                // A child that ended cannot reach the barrier any more.
                if (count($pool->running()) < count($specs)) {
                    $ended = true;
                    break;
                }
                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    // Stopped while still held at (or before) the barrier, so
                    // no child runs its side of the race after a timeout and
                    // a second attempt starts from the same state.
                    $pool->stop(5, SIGKILL);
                    break;
                }

                usleep(20_000);
            }
        } finally {
            $lock->select('select pg_advisory_unlock(?)', [$key]);
        }

        $results = $pool->wait();

        $lock->disconnect();
        DB::purge(self::CONNECTION);

        if ($ended) {
            throw new RaceChildFailed(sprintf('a child ended before the barrier (%d of %d waiting): %s', $waiting, $n, self::describe($results)));
        }
        if ($timedOut) {
            return sprintf('%d of %d at the barrier after %.1f s; %s', $waiting, $n, microtime(true) - $started, self::describe($results));
        }

        return array_map(self::result(...), array_values($results->collect()->all()));
    }

    /** What each child did: exit code, boot time, and the end of its output. */
    private static function describe(mixed $results): string
    {
        return collect($results->collect()->all())->map(fn (ProcessResult $r, $i) => sprintf(
            'child %s: exit %s, %s',
            $i,
            var_export($r->exitCode(), true),
            trim(substr($r->errorOutput().$r->output(), -300)),
        ))->implode(' | ');
    }

    private static function lockConnection(): ConnectionInterface
    {
        config(['database.connections.'.self::CONNECTION => config('database.connections.'.config('database.default'))]);
        DB::purge(self::CONNECTION);

        return DB::connection(self::CONNECTION);
    }

    /**
     * @param  list<array{point: string, scenario: string, args?: list<string>, env?: array<string, string>}>  $specs
     */
    private static function start(array $specs, int $key): InvokedProcessPool
    {
        return Process::pool(function (Pool $pool) use ($specs, $key) {
            foreach ($specs as $index => $spec) {
                $pool->as((string) $index)
                    ->path(base_path())
                    ->timeout(180)
                    ->env([
                        'APP_ENV' => 'testing',
                        'TESSERARR_TEST_BARRIER' => 'advisory',
                        'TESSERARR_TEST_BARRIER_POINT' => $spec['point'],
                        'TESSERARR_TEST_BARRIER_KEY' => (string) $key,
                        // Extra environment of one child, e.g. a cache store all children share.
                        ...($spec['env'] ?? []),
                    ])
                    // `--` ends the options: an argument may start with "-"
                    // (a base64url token does one time in 64), which the
                    // console would read as an unknown option and end the
                    // child before the barrier (the flake of task review I2).
                    ->command([PHP_BINARY, 'artisan', 'tesserarr:test:race', '--', $spec['point'], $spec['scenario'], ...($spec['args'] ?? [])]);
            }
        })->start();
    }

    /**
     * Sessions blocked on this key. A key below 2^32 is stored with
     * classid 0, objid = key and objsubid 1 (single bigint form).
     */
    private static function waiters(ConnectionInterface $connection, int $key): int
    {
        return (int) $connection->scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and not granted and classid = 0 and objid = ? and objsubid = 1",
            [$key],
        );
    }

    /**
     * @return array{exit: int|null, ok: bool, result: mixed, error: string|null, output: string}
     */
    private static function result(ProcessResult $process): array
    {
        $lines = array_values(array_filter(explode("\n", trim($process->output()))));
        $payload = json_decode((string) end($lines), true);

        return [
            'exit' => $process->exitCode(),
            'ok' => $process->successful() && is_array($payload) && ($payload['ok'] ?? false) === true,
            'result' => is_array($payload) ? ($payload['result'] ?? null) : null,
            'error' => is_array($payload) ? ($payload['error'] ?? null) : trim($process->errorOutput()),
            'output' => $process->output(),
        ];
    }
}
