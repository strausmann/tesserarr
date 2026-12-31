<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use RuntimeException;

/** Stops a mail that no longer holds, immediately before it is handed to the transport (ComposesAppMail). */
final class MailWithdrawn extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The mail was withdrawn: '.$reason);
    }
}
