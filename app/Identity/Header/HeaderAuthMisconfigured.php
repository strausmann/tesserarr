<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Header;

use RuntimeException;

/**
 * The header sign-in is set up wrongly (a secret that is too short, an
 * address that is none, an unknown portal): the process does not start, and
 * the message names the variable. It never contains the secret.
 */
final class HeaderAuthMisconfigured extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
