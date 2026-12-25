<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Probes;

use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * A connection that failed, with the error number of the operating system (errno of the last address tried, 0 when
 * there is none). The message of the HTTP client says "Could not connect to server" for a refused port and for an
 * unreachable network alike, so the class of the failure is read from this number (TransportFailure).
 */
final class ConnectFailed extends ConnectionException
{
    public function __construct(string $message, public readonly int $osError, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
