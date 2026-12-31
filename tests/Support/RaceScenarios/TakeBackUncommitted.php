<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Concurrency\ConcurrencyBarrier;
use App\Mfa\SignInEpoch;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Takes the account of the first argument back (holds its row and raises the
 * sign-in epoch, as a lock or recovery does), and commits only once the other
 * side waits for a lock or had time to finish without one.
 */
final class TakeBackUncommitted implements RaceScenario
{
    private const WAIT_SECONDS = 5.0;

    public function __construct(private readonly ConcurrencyBarrier $barrier) {}

    public function run(array $arguments): mixed
    {
        $signal = self::signalConnection();

        DB::beginTransaction();
        $user = User::query()->where('username', $arguments[0])->lockForUpdate()->firstOrFail();
        SignInEpoch::raise($user);

        $this->barrier->reached('session.epoch');

        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (microtime(true) < $deadline && ! self::somebodyWaits($signal)) {
            usleep(20_000);
        }
        $waited = self::somebodyWaits($signal);

        DB::commit();
        $signal->disconnect();

        return ['waited' => $waited];
    }

    private static function somebodyWaits(ConnectionInterface $signal): bool
    {
        return (int) $signal->scalar("select count(*) from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock'") > 0;
    }

    private static function signalConnection(): ConnectionInterface
    {
        config(['database.connections.race_signal' => config('database.connections.'.config('database.default'))]);
        DB::purge('race_signal');

        return DB::connection('race_signal');
    }
}
