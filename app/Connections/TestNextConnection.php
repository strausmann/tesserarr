<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use App\Audit\Actor;
use App\Authorization\Authorizer;
use App\Authorization\Permission;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One step of "Test all": tests the connection at `$index` of the run `$runId`, then queues the next step. Each
 * result is stored and audited by ConnectionTester like a single test, and the open pages are told after each one.
 *
 * - One connection per job, on the queue of the mail worker: a step is short (a probe takes up to 10 seconds, a
 *   Syncthing behind a satellite up to 25), well inside `retry_after` of that queue, and the worker serves the other
 *   jobs between two steps. The step is not a rescan and must not wait behind one.
 * - The run is the cache entry of ConnectionTestRun: a step whose run is not the one that exists (it was ended)
 *   does nothing, and does not queue another.
 * - A connection that fails to test does not stop the others: the probes report a failure as a result, and an
 *   unexpected exception is logged by its class only and the run goes on.
 * - One try: a second try of a half-done step would test the service twice.
 */
final class TestNextConnection implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** @param  int  $epoch  the sign-in epoch of the account when the run was started */
    public function __construct(public readonly string $runId, public readonly int $userId, public readonly int $index, public readonly int $epoch = 0) {}

    public function handle(ConnectionTester $tester): void
    {
        $run = ConnectionTestRun::record();
        if ($run === null || $run['id'] !== $this->runId) {
            return;
        }

        // The run belongs to who started it: it ends with their account, a lock or a recovery of it, and does not go on
        // as the console; nor once it lost the right to manage connections. Asked before every step.
        $user = User::query()->find($this->userId);
        if ($user === null || $user->isBlocked() || (int) $user->getAttribute('sign_in_epoch') !== $this->epoch || ! app(Authorizer::class)->holds($user, Permission::ConnectionsManage)) {
            ConnectionTestRun::finish($this->runId, 'cancelled');
            ConnectionTestRun::announce(0, 0);

            return;
        }

        $connection = isset($run['ids'][$this->index]) ? Connection::query()->find($run['ids'][$this->index]) : null;
        if (! ConnectionTestRun::step($this->runId, $this->index, $connection?->slug)) {
            return;
        }
        ConnectionTestRun::announceStep($this->runId, $this->index, $run['total']);

        if ($connection !== null) {
            try {
                $tester->test($connection, Actor::user($user));
            } catch (Throwable $e) {
                Log::warning('Testing all connections: one test failed.', ['exception' => $e::class]);
            }
        }

        $next = $this->index + 1;
        if ($next >= $run['total']) {
            ConnectionTestRun::step($this->runId, $next, null);
            ConnectionTestRun::finish($this->runId, 'done');
            ConnectionTestRun::announce(0, 0);

            return;
        }

        ConnectionTestRun::step($this->runId, $next, null);
        try {
            dispatch(new self($this->runId, $this->userId, $next, $this->epoch));
        } catch (Throwable $e) {
            Log::warning('Testing all connections: the next step could not be queued.', ['exception' => $e::class]);
            ConnectionTestRun::finish($this->runId, 'cancelled');
            ConnectionTestRun::announce(0, 0);
        }
    }

    public function failed(Throwable $failure): void
    {
        ConnectionTestRun::finish($this->runId, 'cancelled');
        ConnectionTestRun::announce(0, 0);
    }
}
