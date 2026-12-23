<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Database\ConnectionInterface;

/**
 * Waits until one named child process is blocked behind a lock the test itself holds.
 *
 * "Some ungranted lock exists" is not that: a waiter left over from another test, or a second
 * child, satisfies it too early. This asks PostgreSQL which sessions the holder's backend blocks
 * (pg_blocking_pids) and keeps only the one whose application name is the child's. The child sets
 * its name through the PGAPPNAME environment variable, which libpq reads at connect time.
 *
 * The holder may be inside a transaction (a row lock is held by one); the statistics snapshot of
 * such a transaction is cleared before every look.
 */
final class ChildLockWait
{
    public const TIMED_OUT = 'timed out';

    public const CHILD_ENDED = 'child ended';

    /**
     * @param  Closure(): bool  $childRunning  false once the child process has ended: it cannot block any more
     * @return string|null null once the child is blocked; otherwise TIMED_OUT or CHILD_ENDED
     */
    public static function until(ConnectionInterface $holder, string $applicationName, Closure $childRunning, float $seconds): ?string
    {
        $holderPid = (int) $holder->scalar('select pg_backend_pid()');
        $deadline = microtime(true) + $seconds;

        while (! self::blocked($holder, $holderPid, $applicationName)) {
            // Checked after the query: a child that blocked and then ended still counts as blocked above.
            if (! $childRunning()) {
                return self::CHILD_ENDED;
            }
            if (microtime(true) >= $deadline) {
                return self::TIMED_OUT;
            }
            usleep(20_000);
        }

        return null;
    }

    private static function blocked(ConnectionInterface $holder, int $holderPid, string $applicationName): bool
    {
        // Inside a transaction pg_stat_activity is a snapshot of the first read (stats_fetch_consistency);
        // the holder of a row lock is in one, and without this it would never see a child that blocks later.
        $holder->select('select pg_stat_clear_snapshot()');

        return (int) $holder->scalar(
            'select count(*) from pg_stat_activity where application_name = ? and ? = any(pg_blocking_pids(pid))',
            [$applicationName, $holderPid],
        ) > 0;
    }
}
