<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Mail\MailDeliveryFailed;
use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use App\Support\SelfTest\Heartbeat;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Throwable;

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
    /** Days a stopped mail is warned about. */
    public const STOPPED_MAIL_DAYS = 7;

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
     * The mails that failed for good in the last 7 days (STOPPED_MAIL_DAYS), by reason: the reason of a
     * MailDeliveryFailed (the part after the class of the failure; `delivery` for a failure that has none), and
     * `max_attempts` for a mail job that the queue ended for having been tried too often. A failed job that was
     * looked at is removed with `artisan queue:forget <id>`; the check never reads a table that is not there
     * (QUEUE_FAILED_DRIVER=null) and does not fail when it cannot be read.
     *
     * @return array<string, int>
     */
    private function stoppedMail(): array
    {
        if (in_array(config('queue.failed.driver'), [null, 'null'], true) || ! is_string(config('queue.failed.table'))) {
            return [];
        }
        try {
            $rows = DB::connection(config('queue.failed.database'))->table((string) config('queue.failed.table'))
                ->where('failed_at', '>=', now()->subDays(self::STOPPED_MAIL_DAYS))
                ->where(fn ($query) => $query
                    ->where('exception', 'like', str_replace('\\', '\\\\', MailDeliveryFailed::class).'%')
                    ->orWhere(fn ($ended) => $ended
                        ->where('exception', 'like', str_replace('\\', '\\\\', MaxAttemptsExceededException::class).'%')
                        ->where('payload', 'like', '%'.str_replace('\\', '\\\\\\\\', SendQueuedMailable::class).'%')))
                ->orderByDesc('id')->limit(200)->pluck('exception');
        } catch (Throwable) {
            return [];
        }

        $found = [];
        foreach ($rows as $text) {
            // "App\Mail\MailDeliveryFailed: Mail delivery failed (<Class>:<reason>[:<detail>], code 0); ..."
            $reason = str_starts_with((string) $text, MaxAttemptsExceededException::class) ? 'max_attempts'
                : (preg_match('/Mail delivery failed \([^():,]*:([a-z0-9_]{1,40})/i', (string) $text, $match) === 1 ? $match[1] : 'delivery');
            $found[$reason] = ($found[$reason] ?? 0) + 1;
        }
        ksort($found);

        return $found;
    }
}
