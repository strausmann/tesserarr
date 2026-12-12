<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use RuntimeException;

/** The change would leave the account without any way to sign in (an identity, a passkey or a password). */
final class LastLoginMethodProtected extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The change would remove the last sign-in method of the account; connect another one first.');
    }
}
