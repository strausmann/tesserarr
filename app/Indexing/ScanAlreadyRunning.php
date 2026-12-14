<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

use RuntimeException;

/** A scan of this media share is running already: at most one at a time (task 18a). */
final class ScanAlreadyRunning extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A scan of this media share is running already.');
    }
}
