<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Accounts;

use RuntimeException;

/** Nobody removes their own account. */
final class CannotRemoveSelf extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('You cannot remove your own account.');
    }
}
