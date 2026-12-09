<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Identity\Identity;
use App\Identity\LastLoginMethodProtected;
use App\Identity\LoginMethodGuard;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;

/**
 * Removes every identity of the account named in the first argument
 * through LoginMethodGuard::assertKeepsOne, which stops at the barrier point
 * `login-methods.check` after the change and before it counts the ways in.
 * Like Demote, the removal commits only once the other side has counted as
 * well or waits at the advisory lock of the account: with the lock exactly
 * one of two removals wins, without it both see the other way still there
 * and both commit.
 */
final class UnlinkIdentity implements RaceScenario
{
    private const WAIT_SECONDS = 10.0;

    public function __construct(private readonly LoginMethodGuard $guard) {}

    public function run(array $arguments): mixed
    {
        $user = User::query()->where('username', $arguments[0])->firstOrFail();
        $signal = self::signalConnection();
        $key = (int) Env::get('TESSERARR_TEST_BARRIER_KEY') + 1;

        DB::beginTransaction();

        try {
            $this->guard->assertKeepsOne($user, fn () => Identity::query()->where('user_id', $user->getKey())->delete());
        } catch (LastLoginMethodProtected) {
            DB::rollBack();

            return ['removed' => false];
        }

        // "I have counted": a shared lock held on a connection of its own.
        $signal->select('select pg_advisory_lock_shared(?)', [$key]);

        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (microtime(true) < $deadline && ! self::otherSideDone($signal, $key, (int) $user->getKey())) {
            usleep(10_000);
        }

        DB::commit();
        $signal->disconnect();

        return ['removed' => true];
    }

    /** Both sides have counted, or the other one waits at the lock of the guard. */
    private static function otherSideDone(ConnectionInterface $signal, int $key, int $userId): bool
    {
        $counted = (int) $signal->scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and granted and mode = 'ShareLock' and classid = 0 and objid = ? and objsubid = 1",
            [$key],
        );
        $waiting = (int) $signal->scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and not granted and objsubid = 1 and ((classid::bigint << 32) | objid::bigint) = hashtext(?)::bigint",
            [LoginMethodGuard::lockKey($userId)],
        );

        return $counted >= 2 || $waiting >= 1;
    }

    private static function signalConnection(): ConnectionInterface
    {
        config(['database.connections.race_signal' => config('database.connections.'.config('database.default'))]);
        DB::purge('race_signal');

        return DB::connection('race_signal');
    }
}
