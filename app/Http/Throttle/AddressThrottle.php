<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Throttle;

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use RuntimeException;

/**
 * The `throttle` of the framework with one change: the key of a request without a signed-in person.
 *
 * The framework keys a guest by SHA-1 of `domain|address`. With the database cache store that is a row anyone who
 * reads the database or a backup of it can read, and an IPv4 address has only 2^32 values: every SHA-1 can be turned
 * back into an address by trying them all (ADR-0024, point 4). Here the guest is {@see AddressKey::of()}, an HMAC.
 *
 * Nothing else differs: the limits, the headers, the answer, the counter name and the key of a signed-in person are
 * the framework's (`throttle:N,M,<counter>`). Bound to the alias `throttle` in bootstrap/app.php; the named limiters
 * (`throttle:login`) build their keys with AddressKey themselves.
 */
final class AddressThrottle extends ThrottleRequests
{
    /** @param  Request  $request */
    protected function resolveRequestSignature($request)
    {
        if ($request->user() !== null) {
            return parent::resolveRequestSignature($request);
        }
        $route = $request->route();
        if ($route === null) {
            throw new RuntimeException('Unable to generate the request signature. Route unavailable.');
        }

        return AddressKey::of((string) $request->ip()).((string) $route->getDomain() === '' ? '' : '|'.$route->getDomain());
    }
}
