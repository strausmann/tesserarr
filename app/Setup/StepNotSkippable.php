<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Setup;

use RuntimeException;

/** A required step cannot be skipped: the first run is not complete without it. */
final class StepNotSkippable extends RuntimeException
{
    public function __construct(public readonly SetupStep $step)
    {
        parent::__construct('A required step cannot be skipped.');
    }
}
