<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use App\Audit\Actor;
use App\Broadcasting\ConnectionTestProgress;
use App\Indexing\RescanFolder;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Alle testen" of the status page, in the queue worker: every connection is tested in turn (never two at once, the
 * probes take up to ten seconds and a Syncthing behind a satellite up to 25), each result is stored and audited by
 * ConnectionTester like a single test, and the page is told after each one.
 *
 * - One run at a time: the controller takes the lock of ConnectionTestRun before it queues, the job gives it back.
 * - A connection that fails to test does not stop the others: the probes report a failure as a result, and an
 *   unexpected exception is logged by its class only and the run goes on.
 * - It takes no new connection after ConnectionTestRun::BUDGET_SECONDS, so it ends before its lock does.
 * - One try: a second run would only meet the lock of the first.
 * - On the long-running connection of the rescans: it must not hold back mail, and the worker for it already exists.
 */
final class TestAllConnections implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = ConnectionTestRun::LOCK_SECONDS - 10;

    public function __construct(public readonly int $userId, public readonly string $lockOwner, public readonly int $budgetSeconds = ConnectionTestRun::BUDGET_SECONDS)
    {
        $this->onConnection(RescanFolder::CONNECTION)->onQueue('rescans');
    }

    public function handle(ConnectionTester $tester): void
    {
        // The lock outlives this run only by its seconds: a job that waited in the queue for longer finds it expired
        // (or in the hands of a newer run) and must not start a second run beside that one. It gives back nothing.
        if ($this->lockOwner !== '' && ! ConnectionTestRun::restoreLock($this->lockOwner)->isOwnedByCurrentProcess()) {
            Log::notice('Testing all connections: the lock of this run is gone, nothing was tested.');

            return;
        }

        $started = microtime(true);

        try {
            $user = User::query()->find($this->userId);
            $actor = $user === null ? Actor::console() : Actor::user($user);
            $connections = Connection::query()->orderBy('id')->get();
            $total = $connections->count();
            $done = 0;

            foreach ($connections as $connection) {
                if (microtime(true) - $started > $this->budgetSeconds) {
                    break;
                }
                ConnectionTestRun::remember($total, $done, $connection->slug);
                $this->announce($done, $total);

                try {
                    $tester->test($connection, $actor);
                } catch (Throwable $e) {
                    Log::warning('Testing all connections: one test failed.', ['exception' => $e::class]);
                }
                $done++;
            }
        } finally {
            ConnectionTestRun::forget();
            $this->announce(0, 0);
            $this->releaseLock();
        }
    }

    public function failed(Throwable $failure): void
    {
        ConnectionTestRun::forget();
        $this->releaseLock();
    }

    private function announce(int $done, int $total): void
    {
        try {
            event(new ConnectionTestProgress($done, $total));
        } catch (Throwable $e) {
            // The live server is down: the page polls instead. The run does not depend on it.
            Log::notice('Testing all connections: the progress was not announced.', ['exception' => $e::class]);
        }
    }

    private function releaseLock(): void
    {
        if ($this->lockOwner !== '') {
            ConnectionTestRun::restoreLock($this->lockOwner)->release();
        }
    }
}
