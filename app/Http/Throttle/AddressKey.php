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
 * - an IPv4-mapped IPv6 address (`::ffff:203.0.113.7`) and an address of the NAT64 prefix (`64:ff9b::/96`, RFC 6052:
 *   the IPv4 address sits in the lower 32 bits) are the IPv4 address: the clients behind a translator stay apart;
 * - a zone identifier (`fe80::1%eth0`) is cut off;
 * - the spelling does not matter (`2001:db8::1` and `2001:0DB8:0:0:0:0:0:1` are one);
 * - a PUBLIC IPv6 address is the network of its first 64 bits: a customer is given a /64 at least and chooses the lower
 *   64 bits freely, so counting per full address would be no limit at all against guessing. The consequence is the
 *   same as for IPv4 behind a NAT: a household or a site with one public /64 counts as one source, also on the token
 *   path (600 a minute for all of it). A private address (unique local `fc00::/7`, link-local `fe80::/10`, loopback)
 *   is NOT shortened: those networks are shared by all the machines of a site or of an overlay (a mesh VPN gives its
 *   peers one prefix), where every machine has its own address and none of them can choose another.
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
        $bare = explode('%', trim($address), 2)[0];
        $packed = @inet_pton($bare);
        if ($packed === false) {
            return $address;
        }
        if (strlen($packed) === 16) {
            $mapped = str_starts_with($packed, str_repeat("\0", 10)."\xff\xff");
            $nat64 = str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\0", 8));
            if ($mapped || $nat64) {
                return (string) inet_ntop(substr($packed, 12));
            }
            if (self::isPrivate($packed)) {
                return (string) inet_ntop($packed);
            }

            return (string) inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
        }

        return (string) inet_ntop($packed);
    }

    /** Unique local (fc00::/7), link-local (fe80::/10) and the loopback of IPv6: the addresses of one site or overlay. */
    private static function isPrivate(string $packed): bool
    {
        $first = ord($packed[0]);
        $second = ord($packed[1]);

        return ($first & 0xFE) === 0xFC
            || ($first === 0xFE && ($second & 0xC0) === 0x80)
            || $packed === str_repeat("\0", 15)."\x01";
    }
}
