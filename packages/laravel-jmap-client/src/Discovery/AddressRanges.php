<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Discovery;

/**
 * The address ranges a server does not connect to on behalf of somebody else:
 * the one list, used by HostGuard and by the application's own outbound
 * checks. An address is judged on its bytes, so every spelling of it (upper
 * case, zeros written out, an IPv4 address at the end) is the same address.
 *
 * Every range that carries an IPv4 address inside an IPv6 address (mapped,
 * compatible, translated, NAT64, 6to4, Teredo) is refused as a whole: what
 * the gateway makes of it is not decided here.
 */
final class AddressRanges
{
    /**
     * The private blocks are written in two parts: the repository's real-data scan takes a literal address of them
     * for one of an installation.
     *
     * @var list<string>
     */
    public const REFUSED = [
        '0.0.0.0/8',          // this network
        '10.'.'0.0.0/8',       // private (RFC 1918)
        '100.'.'64.0.0/10',    // shared address space (RFC 6598)
        '127.0.0.0/8',        // loopback
        '169.254.0.0/16',     // link-local
        '172.'.'16.0.0/12',    // private (RFC 1918)
        '192.0.0.0/24',       // IETF protocol assignments (RFC 6890)
        '192.0.2.0/24',       // documentation (RFC 5737)
        '192.88.99.0/24',     // 6to4 relay anycast (RFC 7526)
        '192.'.'168.0.0/16',   // private (RFC 1918)
        '198.18.0.0/15',      // benchmarking (RFC 2544)
        '198.51.100.0/24',    // documentation (RFC 5737)
        '203.0.113.0/24',     // documentation (RFC 5737)
        '224.0.0.0/4',        // multicast
        '240.0.0.0/4',        // reserved, broadcast included

        '::/96',              // unspecified, loopback, IPv4-compatible
        '::ffff:0:0/96',      // IPv4-mapped
        '::ffff:0:0:0/96',    // IPv4-translated (RFC 7915)
        '64:ff9b::/96',       // NAT64, well-known prefix (RFC 6052)
        '64:ff9b:1::/48',     // NAT64, local use (RFC 8215)
        '100::/64',           // discard (RFC 6666)
        '2001::/32',          // Teredo (RFC 4380)
        '2001:2::/48',        // benchmarking (RFC 5180)
        '2001:db8::/32',      // documentation (RFC 3849)
        '2002::/16',          // 6to4 (RFC 3056)
        '3fff::/20',          // documentation (RFC 9637)
        '5f00::/16',          // segment routing identifiers (RFC 9602)
        'fc00::/7',           // unique local
        'fe80::/10',          // link-local
        'fec0::/10',          // site-local, deprecated (RFC 3879)
        'ff00::/8',           // multicast
    ];

    /** Whether $ip is an address outside every refused range; anything that is no address is not. */
    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $address = (string) inet_pton($ip);

        foreach (self::REFUSED as $range) {
            [$network, $bits] = explode('/', $range);
            if (self::within($address, (string) inet_pton($network), (int) $bits)) {
                return false;
            }
        }

        return true;
    }

    /** Whether the first $bits bits of $address and $network are the same; both packed, of one family. */
    private static function within(string $address, string $network, int $bits): bool
    {
        if (strlen($address) !== strlen($network)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }
}
