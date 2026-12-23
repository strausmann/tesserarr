<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;
use App\Support\SelfTest\ProxyNotice;

/**
 * Requests keep arriving with X-Forwarded-For from a private address that TESSERARR_TRUSTED_PROXIES does not name:
 * a reverse proxy the instance does not trust. Only a warning, and one that fades by itself (see ProxyNotice): any
 * client on the private side of the network can send that header by hand.
 */
final class ProxyCheck implements Check
{
    public function __construct(private readonly ProxyNotice $notice) {}

    public function id(): string
    {
        return 'proxy';
    }

    public function run(): CheckResult
    {
        return $this->notice->raised()
            ? CheckResult::warn($this->id(), 'untrusted_proxy')
            : CheckResult::ok($this->id());
    }
}
