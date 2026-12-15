<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use App\Support\SelfTest\Heartbeat;

/**
 * A queue worker of the default connection looped in the last two minutes.
 * With the synchronous queue nothing is queued, so there is no worker to ask
 * (a warning: mail and announcements are then sent inside the request).
 */
final class WorkerCheck implements Check
{
    public function __construct(private readonly Heartbeat $heartbeat) {}

    public function id(): string
    {
        return 'worker';
    }

    public function run(): CheckResult
    {
        $connection = (string) config('queue.default');
        if ($connection === 'sync') {
            return CheckResult::warn($this->id(), 'sync');
        }

        $age = $this->heartbeat->age(Heartbeat::workerName($connection));
        if ($age === null) {
            return CheckResult::fail($this->id(), 'never');
        }

        return $age < Heartbeat::STALE_AFTER
            ? CheckResult::ok($this->id(), 'ok', ['seconds' => $age])
            : CheckResult::fail($this->id(), 'stale', ['seconds' => $age]);
    }
}
