<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Discovery;

/** The DNS lookups discovery needs; an interface so tests answer them. */
interface DnsResolver
{
    /**
     * The SRV records of a name, as the DNS returned them.
     *
     * @return list<array{target: string, port: int, priority: int, weight: int}>
     */
    public function srv(string $name): array;

    /**
     * The IPv4 and IPv6 addresses of a host.
     *
     * @return list<string>
     */
    public function addresses(string $host): array;
}
