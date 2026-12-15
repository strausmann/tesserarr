<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support\SelfTest\Checks;

use App\Support\SelfTest\Check;
use App\Support\SelfTest\CheckResult;

/**
 * The WebSocket server answers on the address the application announces to
 * (broadcasting.connections.reverb.options). Without an app key the live
 * pages poll instead, which is a warning, not a failure. Neither the host nor
 * the port is shown.
 */
final class ReverbCheck implements Check
{
    private const TIMEOUT_SECONDS = 2.0;

    public function id(): string
    {
        return 'reverb';
    }

    public function run(): CheckResult
    {
        $key = config('broadcasting.connections.reverb.key');
        $host = (string) config('broadcasting.connections.reverb.options.host');
        if (! is_string($key) || $key === '' || $host === '') {
            return CheckResult::warn($this->id(), 'not_configured');
        }

        $port = (int) config('broadcasting.connections.reverb.options.port');
        $socket = @stream_socket_client(sprintf('tcp://%s:%d', $host, $port), $errno, $error, self::TIMEOUT_SECONDS);
        if ($socket === false) {
            return CheckResult::fail($this->id(), 'unreachable');
        }
        fclose($socket);

        return CheckResult::ok($this->id());
    }
}
