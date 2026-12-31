<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Discovery;

use Closure;
use Strausmann\JmapClient\Exceptions\HostNotAllowed;

/**
 * Keeps requests that follow addresses from outside (an e-mail domain, a
 * redirect, an SRV record, a URL in a metadata document) on https and away
 * from the private network: every range of AddressRanges (loopback, private,
 * link-local, carrier-grade NAT, multicast, addresses that carry an IPv4
 * address, reserved) is refused unless private hosts are allowed.
 *
 * The check resolves the host once and hands back a curl option that pins
 * the connection to exactly the addresses it checked, so a second lookup
 * (DNS rebinding) cannot point the request elsewhere.
 */
final class HostGuard
{
    /**
     * @param  bool|Closure(): bool  $allowPrivate  a closure is asked on every check, so a
     *                                              long-lived guard follows a changed setting
     */
    public function __construct(
        private readonly DnsResolver $dns,
        private readonly bool|Closure $allowPrivate = false,
    ) {}

    /**
     * Checks a URL and returns the options of the request to it.
     *
     * @return array<string, mixed>
     *
     * @throws HostNotAllowed
     */
    public function check(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host']) || $parts['host'] === '') {
            throw new HostNotAllowed('not_https');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new HostNotAllowed('credentials_in_url');
        }

        // Refused before anything is resolved: a name curl would rewrite is looked up past the pin (PinnedHost).
        if (! PinnedHost::acceptsUrl($url) || ! PinnedHost::accepts($parts['host'])) {
            throw new HostNotAllowed('bad_host');
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? 443);
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->dns->addresses($host);
        if ($addresses === []) {
            throw new HostNotAllowed('unresolvable');
        }

        $allowPrivate = $this->allowPrivate instanceof Closure ? ($this->allowPrivate)() : $this->allowPrivate;
        if (! $allowPrivate) {
            foreach ($addresses as $address) {
                if (! self::isPublic($address)) {
                    throw new HostNotAllowed('private_address');
                }
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        return ['curl' => [CURLOPT_RESOLVE => [PinnedHost::entry($host, $port, $addresses)]]];
    }

    public static function isPublic(string $ip): bool
    {
        return AddressRanges::isPublic($ip);
    }
}
