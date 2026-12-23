<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use RuntimeException;

/**
 * An operator change would leave accounts without any usable way to sign in (#222, ADR-0022). The change was rolled
 * back. $affected is how many accounts: the answer names the number, never the accounts.
 */
final class SignInMethodsInUse extends RuntimeException
{
    public function __construct(public readonly int $affected)
    {
        parent::__construct('The change would leave accounts without a way to sign in.');
    }
}
