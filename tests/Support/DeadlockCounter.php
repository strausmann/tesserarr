<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * The number of deadlocks PostgreSQL has resolved in the database of the test.
 *
 * A lock-order test cannot tell "the two waited for each other" from "the two deadlocked, one lost and
 * ran again": the code retries a lost deadlock (EmailConfirmation::ATTEMPTS), the second attempt finds
 * the same state, and the result is the same either way. The counter is the one place where the
 * difference shows. Take it before the race and after the children have ended: a child writes its
 * statistics when it exits, and every worker of `pest --parallel` has its own database, so no other
 * test is counted. The statistics snapshot of a session is cleared first, or the second read would
 * return the first value.
 */
final class DeadlockCounter
{
    public static function read(): int
    {
        DB::select('select pg_stat_clear_snapshot()');

        return (int) DB::scalar('select deadlocks from pg_stat_database where datname = current_database()');
    }
}
