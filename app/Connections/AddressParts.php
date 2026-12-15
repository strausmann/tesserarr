<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

/**
 * The parts of an http or https address that both address classes hold to the same rules: ConnectionAddress (the
 * address Tesserarr asks, the key goes there) and ExternalAddress (the address a link opens, nothing is asked).
 *
 * Refused here: another scheme, a blank, a control character or a backslash (browsers and clients read such an
 * address differently), user name or password, no host, a port outside 1 to 65535, a `.` or `..` in the path.
 * The authority ends at the first `/`, `?` or `#`, so an at sign in a query is no user name.
 *
 * What is left to the caller: the length, whether a query is allowed (`$allowQuery`), and the form that is stored.
 */
final readonly class AddressParts
{
    private function __construct(
        public string $scheme,
        public string $host,
        public ?int $port,
        public string $path,
        public ?string $query,
    ) {}

    /**
     * @param  bool  $allowQuery  false: a query or a fragment is refused as `query`; true: a query is returned, a fragment is refused as `fragment`
     *
     * @throws InvalidAddressParts
     */
    public static function read(string $url, bool $allowQuery): self
    {
        if (preg_match('/\A(https?):\/\//i', $url, $scheme) !== 1) {
            throw new InvalidAddressParts('scheme');
        }
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            throw new InvalidAddressParts('format');
        }
        $parts = parse_url($url);
        if ($parts === false) {
            if (preg_match('/\A[a-z]+:\/\/\//i', $url) === 1) {
                throw new InvalidAddressParts('host');
            }
            // parse_url refuses a port outside what it can read; tell the port apart from the rest.
            throw new InvalidAddressParts(preg_match('/\A[a-z]+:\/\/[^\/?#]*:\d+(\/|\z)/i', $url) === 1 ? 'port' : 'format');
        }
        $rest = substr($url, strlen($scheme[0]));
        $authority = substr($rest, 0, strcspn($rest, '/?#'));
        if (isset($parts['user']) || isset($parts['pass']) || str_contains($authority, '@')) {
            throw new InvalidAddressParts('userinfo');
        }
        $host = $parts['host'] ?? '';
        if ($host === '') {
            throw new InvalidAddressParts('host');
        }
        if (! $allowQuery && (isset($parts['query']) || isset($parts['fragment']) || str_contains($url, '?') || str_contains($url, '#'))) {
            throw new InvalidAddressParts('query');
        }
        if ($allowQuery && (isset($parts['fragment']) || str_contains($url, '#'))) {
            throw new InvalidAddressParts('fragment');
        }
        $port = $parts['port'] ?? null;
        if ($port !== null && $port < 1) {
            throw new InvalidAddressParts('port');
        }
        $path = $parts['path'] ?? '';
        foreach (explode('/', rtrim($path, '/')) as $segment) {
            if ($segment === '..' || $segment === '.') {
                throw new InvalidAddressParts('path');
            }
        }

        return new self(strtolower($parts['scheme'] ?? ''), strtolower($host), $port, $path, $allowQuery ? ($parts['query'] ?? (str_contains($url, '?') ? '' : null)) : null);
    }

    /** `scheme://host` and the port when there is one. */
    public function origin(): string
    {
        return $this->scheme.'://'.$this->host.($this->port !== null ? ':'.$this->port : '');
    }
}
