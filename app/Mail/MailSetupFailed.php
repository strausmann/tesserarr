<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use RuntimeException;

/**
 * A step of the mail settings failed. $reason is a short word the page
 * translates (mail.error.<reason>); nothing a server sent is kept.
 */
final class MailSetupFailed extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Mail setup failed ({$reason}).");
    }
}
