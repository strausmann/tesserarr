<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Privacy\EmailNormalizer;
use Closure;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Job middleware of every queued mail: a delivery that failed in a way the
 * queue must not repeat (MailDeliveryFailed::$retry is false) ends the job at
 * once instead of releasing it for another attempt. A second attempt would
 * send the mail twice when the first one may have gone out, or add a second
 * draft to the sending account.
 *
 * The job lands in failed_jobs with MailDeliveryFailed, which names the
 * reason (submission_unknown, draft_not_removed) and nothing of the mail.
 * Any other failure whose text names an address is replaced by one too:
 * failed_jobs.exception is stored in plain text.
 *
 * A mail taken out of the queue while a worker held it (MailQueuePurge) is not tried again; what did not go out
 * is written here.
 *
 * A mail for an account that has been removed (ADR-0025) is dropped, also
 * when it fails after the removal: nothing of it is sent, retried or stored.
 */
final class FailWithoutRetry
{
    public function handle(SendQueuedMailable $job, Closure $next): void
    {
        if ($this->takenFromQueue($job) || $this->accountGone($job)) {
            return;
        }

        try {
            try {
                SendAttempt::during($job->attempts(), fn () => $next($job));
            } catch (MailDeliveryFailed $failed) {
                throw $failed;
            } catch (Throwable $e) {
                throw EmailNormalizer::containsAddress((string) $e) ? MailDeliveryFailed::from($e) : $e;
            }
        } catch (MailDeliveryFailed $failed) {
            if ($this->takenFromQueue($job, $failed) || $this->accountGone($job)) {
                return;
            }
            if ($failed->retry) {
                throw $failed;
            }

            // The worker logs an exception that reaches it; this one does not.
            report($failed);
            $job->fail($failed);
        } catch (Throwable $e) {
            if ($this->takenFromQueue($job, $e) || $this->accountGone($job)) {
                return;
            }

            throw $e;
        }
    }

    /**
     * Whether the job was taken out of the queue while this worker held it. The one entry of a mail that did not go
     * out is written here: with the failure of the attempt, or with why it was taken out when none was made.
     */
    private function takenFromQueue(SendQueuedMailable $job, ?Throwable $failure = null): bool
    {
        $purge = app(MailQueuePurge::class);
        $uuid = $job->job?->uuid();
        if (! $purge->discarded($uuid)) {
            return false;
        }
        $reason = $purge->claimOwedEntry($uuid);
        if ($reason !== null && $job->mailable instanceof EncryptableMail) {
            $failure === null ? $job->mailable->withdrawn($reason) : $job->mailable->failed($failure);
        }

        return true;
    }

    /**
     * Drops the job of a removed account and writes its one entry: the removal left a job that was being worked on
     * to the worker (MailQueuePurge).
     *
     * @phpstan-impure the account may be removed while the mail is being sent
     */
    private function accountGone(SendQueuedMailable $job): bool
    {
        $id = $job->mailable->accountId ?? null;
        if (! is_int($id) || DB::table('users')->where('id', $id)->sharedLock()->value('id') !== null) {
            return false;
        }
        if ($job->mailable instanceof EncryptableMail) {
            $job->mailable->withdrawn('account_removed');
        }

        return true;
    }
}
