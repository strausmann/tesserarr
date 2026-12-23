<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Concurrency\ConcurrencyBarrier;
use Illuminate\Support\Facades\DB;

/**
 * Takes the username in the first argument as a second redemption or a rename would (#208): the account is committed
 * first, then this process joins the barrier point `invitation.consume` where the redemption waits before its INSERT.
 * The barrier opens only when both are there, so the redemption's INSERT meets a name that is committed whatever the
 * timing of the two processes: the outcome of the race is always the same, not a matter of who is faster.
 */
final class TakeUsername implements RaceScenario
{
    public function __construct(private readonly ConcurrencyBarrier $barrier) {}

    public function run(array $arguments): mixed
    {
        DB::table('users')->insert(['username' => $arguments[0], 'display_name' => 'Early', 'created_at' => now(), 'updated_at' => now()]);

        $this->barrier->reached('invitation.consume');

        return ['outcome' => 'ok'];
    }
}
