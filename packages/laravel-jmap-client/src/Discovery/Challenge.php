<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Discovery;

/**
 * A WWW-Authenticate header (RFC 9110 §11.6.1): which schemes the server
 * accepts, and for Bearer the protected resource metadata URL of RFC 9728
 * §5.1 (`resource_metadata`).
 */
final class Challenge
{
    /** @param list<string> $schemes lower case */
    public function __construct(
        public readonly array $schemes,
        public readonly ?string $resourceMetadata,
    ) {}

    public static function parse(string $header): ?self
    {
        if (trim($header) === '') {
            return null;
        }

        preg_match_all('/(?:\A|,)\s*([A-Za-z][A-Za-z0-9._~+\/-]*)(?=\s|,|\z)/', $header, $schemes);
        $metadata = null;
        if (preg_match('/resource_metadata\s*=\s*"([^"]*)"/i', $header, $found) === 1) {
            $metadata = $found[1];
        } elseif (preg_match('/resource_metadata\s*=\s*([^\s,"]+)/i', $header, $found) === 1) {
            $metadata = $found[1];
        }

        // Parameter names (realm, scope, error) are not schemes.
        $names = array_values(array_unique(array_filter(
            array_map('strtolower', $schemes[1]),
            fn (string $name) => in_array($name, ['bearer', 'basic', 'digest', 'negotiate', 'dpop'], true),
        )));

        return new self($names, $metadata);
    }

    public function offers(string $scheme): bool
    {
        return in_array(strtolower($scheme), $this->schemes, true);
    }
}
