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
 * from the private network: loopback, private ranges (RFC 1918, fc00::/7),
 * link-local, carrier-grade NAT (the shared address space of RFC 6598), multicast and unspecified
 * addresses are refused unless private hosts are allowed.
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

        $pinned = implode(',', array_map(fn (string $ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses));

        return ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"]]];
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // An IPv4 address written as IPv6 (::ffff: followed by the IPv4 address) is judged as IPv4.
        if (preg_match('/\A::ffff:(\d{1,3}(?:\.\d{1,3}){3})\z/i', $ip, $mapped) === 1) {
            $ip = $mapped[1];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = (string) inet_pton($ip);
        if (strlen($packed) === 4) {
            $first = ord($packed[0]);
            $second = ord($packed[1]);

            // The shared address space of RFC 6598 (carrier-grade NAT) and multicast.
            return ! ($first === 100 && $second >= 64 && $second <= 127) && ! ($first >= 224 && $first <= 239);
        }

        // ff00::/8 multicast, fe80::/10 link-local (also refused by NO_RES_RANGE on newer PHP).
        $first = ord($packed[0]);

        return $first !== 0xFF && ! ($first === 0xFE && (ord($packed[1]) & 0xC0) === 0x80);
    }
}
