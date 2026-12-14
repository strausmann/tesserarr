<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use RuntimeException;

/**
 * A scan that did not complete. `reason` is a short code (an error of the
 * satellite such as `unknown_root`, `incomplete`, `expired`), never a path.
 */
final class IndexScanFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, ?\Throwable $previous = null)
    {
        parent::__construct('The scan did not complete: '.$reason, 0, $previous);
    }
}
