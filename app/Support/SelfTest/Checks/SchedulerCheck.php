<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use App\Support\SelfTest\Heartbeat;

/** The scheduler ran a task in the last two minutes (it writes its mark every minute). */
final class SchedulerCheck implements Check
{
    public function __construct(private readonly Heartbeat $heartbeat) {}

    public function id(): string
    {
        return 'scheduler';
    }

    public function run(): CheckResult
    {
        $age = $this->heartbeat->age('scheduler');
        if ($age === null) {
            return CheckResult::fail($this->id(), 'never');
        }

        return $age < Heartbeat::STALE_AFTER
            ? CheckResult::ok($this->id(), 'ok', ['seconds' => $age])
            : CheckResult::fail($this->id(), 'stale', ['seconds' => $age]);
    }
}
