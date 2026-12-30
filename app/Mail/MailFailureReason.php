<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Queue\MaxAttemptsExceededException;
use Throwable;

/** The stable word for why a queued mail stopped: nothing of its text, which may name the recipient. */
final class MailFailureReason
{
    public static function of(Throwable $failure): string
    {
        return match (true) {
            $failure instanceof MailDeliveryFailed => $failure->reason ?? 'delivery',
            $failure instanceof MaxAttemptsExceededException => 'max_attempts',
            default => 'delivery',
        };
    }
}
