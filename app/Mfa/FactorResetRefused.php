<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use RuntimeException;

/**
 * A reset of a second factor that does not happen (FactorReset): the own
 * account, an unknown factor, or a factor the account does not have. The
 * reason is the error key of the answer.
 */
final class FactorResetRefused extends RuntimeException
{
    public const OWN_ACCOUNT = 'own_account';

    public const UNKNOWN_FACTOR = 'unknown_factor';

    public const NOT_THERE = 'not_there';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
