<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Mail\MailDeliveryFailed;
use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use App\Support\SelfTest\Heartbeat;
use Illuminate\Support\Facades\DB;

/**
 * A queue worker of the default connection looped in the last two minutes.
 * With the synchronous queue nothing is queued, so there is no worker to ask
 * (a warning: mail and announcements are then sent inside the request).
 *
 * A worker that runs can still have stopped mails: a delivery that failed for
 * good (MailDeliveryFailed in failed_jobs) is reported as a warning with its
 * number and the reasons, never an address or a link (issue 202).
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

        if ($age >= Heartbeat::STALE_AFTER) {
            return CheckResult::fail($this->id(), 'stale', ['seconds' => $age]);
        }

        $stopped = $this->stoppedMail();
        if ($stopped !== []) {
            return CheckResult::warn($this->id(), 'mail_failed', ['count' => array_sum($stopped), 'reasons' => implode(', ', array_keys($stopped))]);
        }

        return CheckResult::ok($this->id(), 'ok', ['seconds' => $age]);
    }

    /**
     * The mails that failed for good, by reason (the part after the class of
     * the failure; `delivery` for a failure that has none). At most the newest 200.
     *
     * @return array<string, int>
     */
    private function stoppedMail(): array
    {
        $failed = DB::connection(config('queue.failed.database'))->table((string) config('queue.failed.table', 'failed_jobs'));
        $found = [];
        foreach ($failed->where('exception', 'like', str_replace('\\', '\\\\', MailDeliveryFailed::class).'%')->orderByDesc('id')->limit(200)->pluck('exception') as $text) {
            // "App\Mail\MailDeliveryFailed: Mail delivery failed (<Class>:<reason>[:<detail>], code 0); ..."
            $reason = preg_match('/Mail delivery failed \([^():,]*:([a-z0-9_]{1,40})/i', (string) $text, $match) === 1 ? $match[1] : 'delivery';
            $found[$reason] = ($found[$reason] ?? 0) + 1;
        }
        ksort($found);

        return $found;
    }
}
