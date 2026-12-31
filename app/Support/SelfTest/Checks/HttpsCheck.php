<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use App\Support\SelfTest\HttpsNotice;

/**
 * APP_URL is https, but requests for its host arrived as http (see HttpsNotice). A warning that fades by itself.
 */
final class HttpsCheck implements Check
{
    public function __construct(private readonly HttpsNotice $notice) {}

    public function id(): string
    {
        return 'https';
    }

    public function run(): CheckResult
    {
        return $this->notice->raised()
            ? CheckResult::warn($this->id(), 'insecure_request')
            : CheckResult::ok($this->id());
    }
}
