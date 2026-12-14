<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use Illuminate\Console\Scheduling\Schedule;

/**
 * When the folder index of every media share is read again (task 18a): an
 * incremental scan every 6 hours and a full scan once a week. A scan of a
 * subtree is started by hand (`tesserarr:index:rebuild NAME --path=…`, the
 * button "read this folder again" of the level browser later).
 *
 * Both run the command in a process of their own and in the background: a scan
 * of a big share takes minutes, longer than a queue worker may hold a job (the
 * `database` queue takes a job back after 90 s) and longer than the scheduler
 * may wait. At most one scan runs per share (IndexRunner), so a weekly scan
 * that meets an incremental one skips that share and the next run catches up;
 * `withoutOverlapping` keeps the scheduler from starting a second command of the
 * same kind while the first runs.
 *
 * What the two intervals promise: a new, removed or renamed folder shows
 * within 6 hours; a file size changed inside an unchanged folder (a file
 * overwritten in place) shows with the weekly full scan, so sizes can be up to
 * 7 days old.
 */
final class IndexSchedule
{
    public const INCREMENTAL_HOURS = 6;

    /** Sunday, away from the 6-hourly runs (00:00, 06:00, …) and from midnight jobs. */
    public const FULL_DAY = 0;

    public const FULL_TIME = '03:30';

    /** The lock of `withoutOverlapping`, in minutes: longer than the longest scan IndexRunner waits for. */
    private const LOCK_MINUTES = 8 * 60;

    public static function register(Schedule $schedule): void
    {
        $schedule->command('tesserarr:index:rebuild')
            ->name('index-incremental')
            ->cron('0 */'.self::INCREMENTAL_HOURS.' * * *')
            ->withoutOverlapping(self::LOCK_MINUTES)
            ->runInBackground();

        $schedule->command('tesserarr:index:rebuild --full')
            ->name('index-full')
            ->weeklyOn(self::FULL_DAY, self::FULL_TIME)
            ->withoutOverlapping(self::LOCK_MINUTES)
            ->runInBackground();
    }
}
