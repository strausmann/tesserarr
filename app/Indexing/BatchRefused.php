<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use RuntimeException;

/** A batch of a satellite's scan that is not taken: the HTTP status to answer and a short code (never a path). */
final class BatchRefused extends RuntimeException
{
    public function __construct(string $reason, public readonly int $status)
    {
        parent::__construct($reason);
    }
}
