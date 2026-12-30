<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Support\Str;

/**
 * Which pages may open a socket to Reverb (task 22): the addresses the operator named, else the address of the
 * application URL (scheme, host and port), and "*" only when there is neither. A named entry with a scheme is an
 * address too; a bare host name (pattern) accepts every scheme and port of that host. A private channel still needs
 * the signed-in session; this keeps a foreign page from even trying.
 */
final class AllowedOrigins
{
    /**
     * @return list<string>
     */
    public static function from(?string $named, ?string $appUrl): array
    {
        if ($named !== null) {
            return array_values(array_filter(array_map('trim', explode(',', $named)), static fn (string $entry): bool => $entry !== ''));
        }

        return [self::origin((string) $appUrl) ?? '*'];
    }

    /**
     * @param  array<array-key, mixed>  $allowed  the entries of from()
     */
    public static function allows(array $allowed, ?string $origin): bool
    {
        if (in_array('*', $allowed, true)) {
            return true;
        }
        $address = self::origin((string) $origin);
        $host = parse_url((string) $origin, PHP_URL_HOST);
        foreach ($allowed as $entry) {
            $entry = (string) $entry;
            if (str_contains($entry, '://')) {
                if ($address !== null && Str::is(self::origin($entry) ?? $entry, $address)) {
                    return true;
                }
            } elseif (is_string($host) && Str::is(strtolower($entry), strtolower($host))) {
                return true;
            }
        }

        return false;
    }

    /** "scheme://host[:port]" in lower case without a default port, or null for anything that is no address. */
    private static function origin(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $default = ['http' => 80, 'https' => 443, 'ws' => 80, 'wss' => 443][$scheme] ?? null;

        return $scheme.'://'.strtolower($parts['host']).($port === null || $port === $default ? '' : ':'.$port);
    }
}
