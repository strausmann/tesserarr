<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Concurrency\ConcurrencyBarrier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Takes the username in the first argument as a second redemption or a rename would (#208): reaches the barrier
 * point `invitation.consume` together with the redemption, then inserts the account in a transaction of its own and
 * keeps it open until the other side waits on the row (its INSERT blocks on the unique index) before it commits.
 * With that the redemption's INSERT meets a name that is committed only after it waited, which is the window of the
 * issue. When the redemption inserts first, this side waits on it and is refused.
 */
final class TakeUsername implements RaceScenario
{
    private const WAIT_SECONDS = 10.0;

    public function __construct(private readonly ConcurrencyBarrier $barrier) {}

    public function run(array $arguments): mixed
    {
        $this->barrier->reached('invitation.consume');

        DB::beginTransaction();
        try {
            DB::table('users')->insert(['username' => $arguments[0], 'display_name' => 'Early', 'created_at' => now(), 'updated_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            DB::rollBack();

            return ['outcome' => 'refused'];
        }

        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (microtime(true) < $deadline && ! self::someoneWaitsOnUs()) {
            usleep(10_000);
        }
        DB::commit();

        return ['outcome' => 'ok'];
    }

    /** Another session waits for a transaction to end (here: ours, on the unique index). */
    private static function someoneWaitsOnUs(): bool
    {
        return (int) DB::scalar("select count(*) from pg_locks where locktype = 'transactionid' and not granted") > 0;
    }
}
