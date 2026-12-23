<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Http\Security\HstsMaxAge;
use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;

/**
 * TESSERARR_HSTS_MAX_AGE holds a number of seconds or nothing. Anything else (a unit like "300s", a negative number,
 * a word) sends no HSTS at all, and an operator who typed it believes HSTS is on: a warning says so (ADR-0023).
 * The value is not shown, only that it is none.
 */
final class HstsCheck implements Check
{
    public function id(): string
    {
        return 'hsts';
    }

    public function run(): CheckResult
    {
        return HstsMaxAge::isMistake(config('tesserarr.hsts_max_age_setting'))
            ? CheckResult::warn($this->id(), 'invalid')
            : CheckResult::ok($this->id());
    }
}
