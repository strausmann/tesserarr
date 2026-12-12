<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Tests;

use Strausmann\JmapClient\Discovery\DnsResolver;

/** DNS answers for the tests: documentation and private addresses only. */
final class FakeDns implements DnsResolver
{
    /**
     * @param  array<string, list<string>>  $addresses
     * @param  array<string, list<array{target: string, port: int, priority: int, weight: int}>>  $srv
     */
    public function __construct(
        public array $addresses = [],
        public array $srv = [],
    ) {}

    public function srv(string $name): array
    {
        return $this->srv[$name] ?? [];
    }

    public function addresses(string $host): array
    {
        return $this->addresses[$host] ?? [];
    }
}
