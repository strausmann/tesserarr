<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

/**
 * The address of a connection (task 19). The key of the connection is sent to
 * it, so only a plain http or https address of one host is accepted: no other
 * scheme, no user name or password, no query or fragment, no climb in the
 * path, no blank or control character. The stored text is one form of it
 * (lowercase scheme and host, no trailing slash), so two spellings of one
 * place are one place.
 */
final class ConnectionAddress
{
    public const MAX_LENGTH = 2048;

    /**
     * @throws InvalidConnectionAddress
     */
    public static function parse(mixed $given): string
    {
        $url = is_string($given) ? trim($given) : '';
        if (strlen($url) > self::MAX_LENGTH) {
            throw new InvalidConnectionAddress('length');
        }
        if (preg_match('/\A(https?):\/\//i', $url, $scheme) !== 1) {
            throw new InvalidConnectionAddress('scheme');
        }
        // A blank, a control character or a backslash: browsers and clients read such an address differently.
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            throw new InvalidConnectionAddress('format');
        }
        $parts = parse_url($url);
        if ($parts === false) {
            if (preg_match('/\A[a-z]+:\/\/\//i', $url) === 1) {
                throw new InvalidConnectionAddress('host');
            }
            // parse_url refuses a port outside what it can read; tell the port apart from the rest.
            throw new InvalidConnectionAddress(preg_match('/\A[a-z]+:\/\/[^\/?#]*:\d+(\/|\z)/i', $url) === 1 ? 'port' : 'format');
        }
        if (isset($parts['user']) || isset($parts['pass']) || str_contains(explode('/', substr($url, strlen($scheme[0])), 2)[0], '@')) {
            throw new InvalidConnectionAddress('userinfo');
        }
        $host = $parts['host'] ?? '';
        if ($host === '') {
            throw new InvalidConnectionAddress('host');
        }
        if (isset($parts['query']) || isset($parts['fragment']) || str_contains($url, '?') || str_contains($url, '#')) {
            throw new InvalidConnectionAddress('query');
        }
        $port = $parts['port'] ?? null;
        if ($port !== null && $port < 1) {
            throw new InvalidConnectionAddress('port');
        }
        $path = rtrim($parts['path'] ?? '', '/');
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..' || $segment === '.') {
                throw new InvalidConnectionAddress('path');
            }
        }

        return strtolower($parts['scheme'] ?? '').'://'.strtolower($host).($port !== null ? ':'.$port : '').$path;
    }

    /** Whether two addresses lead to the same scheme, host and port (the default port of the scheme counts as no port). */
    public static function sameOrigin(string $a, string $b): bool
    {
        return self::origin($a) === self::origin($b);
    }

    private static function origin(string $url): string
    {
        $parts = parse_url(strtolower($url)) ?: [];
        $scheme = $parts['scheme'] ?? '';
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme.'://'.($parts['host'] ?? '').':'.$port;
    }
}
