<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient;

/** The two URL operations the client needs: resolve a reference, compare origins. */
final class Url
{
    /** A Location header or a URL in a document, resolved against the URL it came from (RFC 3986 §5.2, the common cases). */
    public static function resolve(string $base, string $reference): string
    {
        if (preg_match('#\A[a-z][a-z0-9+.-]*:#i', $reference) === 1) {
            return $reference;
        }

        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($reference, '//')) {
            return ($parts['scheme'] ?? 'https').':'.$reference;
        }
        if (str_starts_with($reference, '/')) {
            return $origin.$reference;
        }

        $path = $parts['path'] ?? '/';
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $origin.($directory === '' ? '/' : $directory).$reference;
    }

    /** scheme://host:port, lower case, with the default port written out. */
    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme.'://'.strtolower($parts['host'] ?? '').':'.$port;
    }

    public static function host(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }
}
