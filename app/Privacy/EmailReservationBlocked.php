<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Privacy;

use RuntimeException;

/**
 * The account held this address a short while ago: its 24 hours are used up,
 * or an operator released it (ADR-0030).
 */
final class EmailReservationBlocked extends RuntimeException
{
    public function __construct(public readonly int $hours)
    {
        parent::__construct(__('account.email.blocked', ['hours' => $hours]));
    }
}
