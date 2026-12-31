<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/** The answer of the mail server was longer than DeadlineStream reads. The message carries nothing of it. */
final class SmtpAnswerTooLarge extends TransportException
{
    public const REASON = 'smtp_answer_too_large';

    public function __construct()
    {
        parent::__construct('The answer of the mail server was too large and the delivery was given up.');
    }
}
