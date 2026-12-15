<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The database answers a trivial query. The reason it does not is never shown (it carries the address). */
final class DatabaseCheck implements Check
{
    public function id(): string
    {
        return 'database';
    }

    public function run(): CheckResult
    {
        try {
            DB::select('select 1');
        } catch (Throwable) {
            return CheckResult::fail($this->id(), 'unreachable');
        }

        return CheckResult::ok($this->id());
    }
}
