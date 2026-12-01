<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Discovery;

/** The resolver of the system, through PHP's dns_get_record(). */
final class SystemDnsResolver implements DnsResolver
{
    public function srv(string $name): array
    {
        $records = @dns_get_record($name, DNS_SRV);
        if (! is_array($records)) {
            return [];
        }

        $found = [];
        foreach ($records as $record) {
            if (isset($record['target'], $record['port']) && is_string($record['target'])) {
                $found[] = [
                    'target' => $record['target'],
                    'port' => (int) $record['port'],
                    'priority' => (int) ($record['pri'] ?? 0),
                    'weight' => (int) ($record['weight'] ?? 0),
                ];
            }
        }

        return $found;
    }

    public function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (! is_array($records)) {
            return [];
        }

        $addresses = [];
        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $addresses[] = $ip;
            }
        }

        return $addresses;
    }
}
