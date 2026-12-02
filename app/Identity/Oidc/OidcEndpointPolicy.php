<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Which addresses of an OIDC provider the server connects to (task 13). The
 * issuer, and every endpoint its discovery document names (keys, token),
 * is a request the server makes on behalf of whoever configured or answers
 * for the provider, so it must not reach into the own network (SSRF):
 *
 * - https only, a host, no user info, no fragment;
 * - every address the host resolves to must be public: no private, loopback,
 *   link-local, CGNAT, documentation, multicast or reserved range, IPv4 also
 *   when mapped into IPv6;
 * - a host name listed in `tesserarr.oidc.private_hosts`
 *   (TESSERARR_OIDC_PRIVATE_HOSTS, set by whoever runs the container) may
 *   resolve to private addresses. An address literal is never on that list:
 *   the operator names a host, not a range;
 * - the connection goes to the address checked here (pinned), so a second
 *   DNS answer cannot swap it for another (DNS rebinding).
 */
final class OidcEndpointPolicy
{
    /** Ranges besides Symfony's private subnets that a server must not reach for a provider. */
    private const ALSO_REFUSED = [
        '192.0.0.0/24',   // IETF protocol assignments (RFC 6890)
        '224.0.0.0/4',    // multicast
        'ff00::/8',       // multicast
        '100::/64',       // discard (RFC 6666)
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * Checks $url without a network lookup: what an operator may save as an
     * issuer. Throws ProviderAddressRefused.
     *
     * @return array{scheme: string, host: string, port: int}
     */
    public function checkSyntax(string $url): array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new ProviderAddressRefused(ProviderAddressRefused::MALFORMED);
        }
        if (strtolower($parts['scheme']) !== 'https') {
            throw new ProviderAddressRefused(ProviderAddressRefused::NOT_HTTPS);
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || $parts['host'] === ''
            || preg_match('/[\s\\\\]/', $url) === 1) {
            throw new ProviderAddressRefused(ProviderAddressRefused::MALFORMED);
        }
        // A trailing dot would make the pinned name (CURLOPT_RESOLVE) differ from
        // the one curl connects to, and curl would resolve again (Codex review).
        if (str_ends_with($parts['host'], '.')) {
            throw new ProviderAddressRefused(ProviderAddressRefused::MALFORMED);
        }
        $host = strtolower($parts['host']);
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false && self::refused($literal)) {
            throw new ProviderAddressRefused(ProviderAddressRefused::PRIVATE_ADDRESS);
        }

        return ['scheme' => 'https', 'host' => $host, 'port' => (int) ($parts['port'] ?? 443)];
    }

    /**
     * Checks $url and resolves its host; returns the address to connect to.
     * Throws ProviderAddressRefused.
     *
     * @return array{host: string, port: int, ip: string}
     */
    public function resolve(string $url): array
    {
        ['host' => $host, 'port' => $port] = $this->checkSyntax($url);
        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            throw new ProviderAddressRefused(ProviderAddressRefused::UNRESOLVED);
        }
        $mayBePrivate = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false
            && in_array($host, self::privateHosts(), true);
        foreach ($addresses as $ip) {
            if (! $mayBePrivate && self::refused($ip)) {
                throw new ProviderAddressRefused(ProviderAddressRefused::PRIVATE_ADDRESS);
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $addresses[0]];
    }

    /** Whether $ip lies in a range the server does not connect to for a provider. */
    public static function refused(string $ip): bool
    {
        return IpUtils::isPrivateIp($ip) || IpUtils::checkIp($ip, self::ALSO_REFUSED);
    }

    /** @return list<string> */
    private static function privateHosts(): array
    {
        $hosts = config('tesserarr.oidc.private_hosts', []);

        return is_array($hosts) ? array_values(array_filter($hosts, is_string(...))) : [];
    }
}
