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
        try {
            $parts = AddressParts::read($url, allowQuery: false);
        } catch (InvalidAddressParts $e) {
            throw new InvalidConnectionAddress($e->reason);
        }

        return $parts->origin().rtrim($parts->path, '/');
    }

    /** Whether two addresses lead to the same scheme, host and port (the default port of the scheme counts as no port). */
    public static function sameOrigin(string $a, string $b): bool
    {
        return self::origin($a) === self::origin($b);
    }

    /** The same origin and the same path (case counts, a trailing slash does not). */
    public static function sameAddress(string $a, string $b): bool
    {
        return self::sameOrigin($a, $b) && self::path($a) === self::path($b);
    }

    private static function path(string $url): string
    {
        return rtrim((string) parse_url($url, PHP_URL_PATH), '/');
    }

    private static function origin(string $url): string
    {
        $parts = parse_url(strtolower($url)) ?: [];
        $scheme = $parts['scheme'] ?? '';
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme.'://'.($parts['host'] ?? '').':'.$port;
    }
}
