<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Discovery;

use InvalidArgumentException;

/**
 * Which host names a connection may be pinned for, and the one builder of
 * CURLOPT_RESOLVE entries.
 *
 * A pin only holds when curl looks up exactly the name that was pinned. curl
 * decodes a percent escape and converts an international name itself and then
 * asks DNS for the result, past the pin. So a host is an address literal or
 * ASCII letters, digits, dots, hyphens and underscores, without a trailing
 * dot; an international name is written in its xn-- form. curl also reads a
 * name whose last label is a number (decimal, octal or 0x…) as an IPv4
 * address and connects there, past the pin: such a host is only accepted as a
 * canonical address literal, which the address rules then judge.
 */
final class PinnedHost
{
    /** Whether $url holds no space and no control character; parse_url() would rename those in the host. */
    public static function acceptsUrl(string $url): bool
    {
        return preg_match('/[\x00-\x20\x7F]/', $url) !== 1;
    }

    /** $host as parse_url() gives it: an IPv6 literal may carry its brackets. */
    public static function accepts(string $host): bool
    {
        $literal = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return preg_match('/\A[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*\z/', $host) === 1
            && preg_match('/(\A|\.)([0-9]+|0[xX][0-9A-Fa-f]*)\z/', $host) !== 1;
    }

    /**
     * The entry that pins $host:$port to $addresses ("host:port:address[,address]", IPv6 in brackets).
     *
     * @param  non-empty-list<string>  $addresses
     */
    public static function entry(string $host, int $port, array $addresses): string
    {
        if (! self::accepts($host)) {
            throw new InvalidArgumentException('This host name cannot be pinned.');
        }
        $pinned = implode(',', array_map(static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses));

        return trim($host, '[]').':'.$port.':'.$pinned;
    }
}
