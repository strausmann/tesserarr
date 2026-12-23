<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Throttle;

use App\Privacy\PiiKeys;

/**
 * The part of a rate-limit key that stands for a source address (ADR-0024, point 4).
 *
 * A counter keyed by the address itself would write the address into the cache in clear text: with the database
 * store a row of the `cache` table, readable by whoever reads the database or a backup of it. The key is an HMAC
 * of the address with the key of the blind index (the same mechanism as the name of a sign-in,
 * LoginResolver::throttleKey): a plain hash would not do, an IPv4 address has only 2^32 values and every one of
 * them can be tried. The same address gives the same key for as long as the key does not change, so the counters
 * of one address still meet, and a reset or a lock-out clears exactly what was counted.
 *
 * A change of the blind index key (a rotation) starts every counter of this kind over, which costs nothing but the
 * minutes or hours of the window it had left.
 */
final class AddressKey
{
    public static function of(string $address): string
    {
        return 'ip:'.hash_hmac('sha256', 'address|'.$address, app(PiiKeys::class)->blindIndex);
    }
}
