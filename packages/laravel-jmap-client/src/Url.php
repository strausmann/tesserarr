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

    /**
     * An absolute https URL with a host, and nothing a browser or a client
     * would read differently (no whitespace or control characters, no user
     * info). Every URL a mail or authorization server hands over (endpoints,
     * verification pages) passes this before it is called, stored or shown:
     * a `javascript:` or `data:` URL in a link is script, an `http:` URL
     * leaks the request.
     */
    public static function isHttps(mixed $url): bool
    {
        if (! is_string($url) || $url === '' || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }

    public static function host(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }
}
