<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/** The SMTP delivery was given up for time. The message names no server and no recipient. */
final class SmtpTooSlow extends TransportException
{
    public const REASON = 'smtp_timeout';

    public function __construct()
    {
        parent::__construct('SMTP delivery took too long and was given up.');
    }
}
