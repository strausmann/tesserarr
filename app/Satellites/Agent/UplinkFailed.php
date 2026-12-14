<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

use RuntimeException;

/** A batch of a scan that the central instance did not take. `reason` is a short code, `status` the HTTP status (0: no answer). */
final class UplinkFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 0)
    {
        parent::__construct($reason);
    }
}
