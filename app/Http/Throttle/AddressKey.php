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
 * The address is put in one form before it is keyed, so that one source cannot be two:
 *
 * - an IPv4-mapped IPv6 address (`::ffff:203.0.113.7`) is the IPv4 address;
 * - an IPv6 address is the network of its first 64 bits: a customer is given a /64 at least and chooses the lower
 *   64 bits freely, so counting per full address would be no limit at all against guessing;
 * - the spelling does not matter (`2001:db8::1` and `2001:0DB8:0:0:0:0:0:1` are one).
 *
 * A change of the blind index key (a rotation) starts every counter of this kind over, which costs nothing but the
 * minutes or hours of the window it had left.
 */
final class AddressKey
{
    public static function of(string $address): string
    {
        return 'ip:'.hash_hmac('sha256', 'address|'.self::normalised($address), app(PiiKeys::class)->blindIndex);
    }

    /** The form of an address that counts as one source (see the class comment); an unreadable value stays as it is. */
    public static function normalised(string $address): string
    {
        $packed = @inet_pton(trim($address));
        if ($packed === false) {
            return $address;
        }
        if (strlen($packed) === 16) {
            if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
                return (string) inet_ntop(substr($packed, 12));
            }

            return (string) inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
        }

        return (string) inet_ntop($packed);
    }
}
