<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Accounts\AccountRemoval;
use App\Authorization\LastOperatorProtected;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\RoleGuard;
use App\Concurrency\ConcurrencyBarrier;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;

/**
 * Removes the account named in the first argument, as the one in the second,
 * after the barrier point `account.remove`.
 *
 * With a third argument `hold` the removal runs inside a transaction of this
 * scenario, committed only once the other side has counted the operators as
 * well or waits at the lock of the guard (as in Demote): the outcome then
 * depends on that lock alone.
 */
final class RemoveAccount implements RaceScenario
{
    private const WAIT_SECONDS = 10.0;

    public function __construct(
        private readonly AccountRemoval $removal,
        private readonly ConcurrencyBarrier $barrier,
    ) {}

    public function run(array $arguments): mixed
    {
        $target = User::query()->where('username', $arguments[0])->firstOrFail();
        $actor = User::query()->where('username', $arguments[1])->firstOrFail();
        $hold = ($arguments[2] ?? null) === 'hold';
        $this->barrier->reached('account.remove');

        if ($hold) {
            DB::beginTransaction();
        }
        try {
            $this->removal->remove($target, $actor);
        } catch (LastOperatorProtected) {
            return $this->end($hold, 'last_operator');
        } catch (PrivilegeEscalation) {
            return $this->end($hold, 'not_allowed');
        } catch (ModelNotFoundException) {
            return $this->end($hold, 'gone');
        }

        if ($hold) {
            $this->waitForTheOtherSide();
            DB::commit();
        }

        return ['outcome' => 'removed'];
    }

    /** @return array{outcome: string} */
    private function end(bool $hold, string $outcome): array
    {
        if ($hold) {
            DB::rollBack();
        }

        return ['outcome' => $outcome];
    }

    /** "I have counted" (a shared lock on a connection of its own), then both have counted or one waits at the guard. */
    private function waitForTheOtherSide(): void
    {
        config(['database.connections.race_signal' => config('database.connections.'.config('database.default'))]);
        DB::purge('race_signal');
        $signal = DB::connection('race_signal');
        $key = (int) Env::get('TESSERARR_TEST_BARRIER_KEY') + 1;
        $signal->select('select pg_advisory_lock_shared(?)', [$key]);

        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (microtime(true) < $deadline && ! $this->otherSideDone($signal, $key)) {
            usleep(10_000);
        }
        // Held until the process ends.
    }

    private function otherSideDone(ConnectionInterface $signal, int $key): bool
    {
        $counted = (int) $signal->scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and granted and mode = 'ShareLock' and classid = 0 and objid = ? and objsubid = 1",
            [$key],
        );
        $waiting = (int) $signal->scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and not granted and objsubid = 1 and ((classid::bigint << 32) | objid::bigint) = hashtext(?)::bigint",
            [RoleGuard::OPERATORS_LOCK],
        );

        return $counted >= 2 || $waiting >= 1;
    }
}
