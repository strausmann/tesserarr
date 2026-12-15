<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use Throwable;

/**
 * Tells a transport failure apart without ever passing its message on: the
 * message of the HTTP client carries the address and sometimes headers. Only
 * the number of the cURL error (and, for 7, two fixed phrases) is read; what
 * comes out is one class of ProbeResult::ERROR_CLASSES. "Could not connect"
 * is the last resort, not the answer to everything: a name that does not
 * resolve, a port nobody listens on, a network that is not reachable, a
 * certificate that is refused and a connection that is cut each get their own
 * class, so that the page says what to look at.
 */
final class TransportFailure
{
    /** cURL errors of the TLS handshake and the certificate checks. */
    private const TLS = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    /** Empty reply (52), send failure (55), receive failure (56): the other side cut the connection. */
    private const CUT = [52, 55, 56];

    public static function classOf(Throwable $e): string
    {
        $message = $e->getMessage();
        $number = preg_match('/cURL error (\d+)/', $message, $found) === 1 ? (int) $found[1] : null;

        return match (true) {
            $number === 28 => 'timeout',
            $number === 6 => 'dns_failed',
            $number === 7 && stripos($message, 'refused') !== false => 'refused',
            $number === 7 && stripos($message, 'unreachable') !== false => 'network_unreachable',
            $number !== null && in_array($number, self::TLS, true) => 'tls_failed',
            $number !== null && in_array($number, self::CUT, true) => 'connection_reset',
            default => 'connect_failed',
        };
    }
}
