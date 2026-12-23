<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Closure;

/**
 * The attempt of the queue job that is sending a mail right now (1 for the
 * first). The transport has no queue job in hand; the job middleware
 * (FailWithoutRetry) puts the number here for the time of the send, and the
 * ledger (MailSendLedger) reads it, so that a mail the queue tries for the
 * second time is looked for before it is sent again even when no record of the
 * first attempt exists.
 */
final class SendAttempt
{
    // worker-safe: set for the time of one send and put back in the finally of during(), so no number outlives a job
    private static ?int $number = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $send
     * @return T
     */
    public static function during(int $number, Closure $send): mixed
    {
        $before = self::$number;
        self::$number = $number;
        try {
            return $send();
        } finally {
            self::$number = $before;
        }
    }

    /** 1 outside a queue job: there is no earlier attempt to know of. */
    public static function current(): int
    {
        return self::$number ?? 1;
    }
}
