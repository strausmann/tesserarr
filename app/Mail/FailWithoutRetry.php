<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Closure;
use Illuminate\Mail\SendQueuedMailable;

/**
 * Job middleware of every queued mail: a delivery that failed in a way the
 * queue must not repeat (MailDeliveryFailed::$retry is false) ends the job at
 * once instead of releasing it for another attempt. A second attempt would
 * send the mail twice when the first one may have gone out, or add a second
 * draft to the sending account.
 *
 * The job lands in failed_jobs with MailDeliveryFailed, which names the
 * reason (submission_unknown, draft_not_removed) and nothing of the mail.
 */
final class FailWithoutRetry
{
    public function handle(SendQueuedMailable $job, Closure $next): void
    {
        try {
            SendAttempt::during($job->attempts(), fn () => $next($job));
        } catch (MailDeliveryFailed $failed) {
            if ($failed->retry) {
                throw $failed;
            }

            $job->fail($failed);
        }
    }
}
