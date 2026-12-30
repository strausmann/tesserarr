<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\Oidc\OidcEndpointPolicy;
use Strausmann\JmapClient\Discovery\HostGuard;

/*
| The ranges a server does not connect to are one list
| (Strausmann\JmapClient\Discovery\AddressRanges). Both checks, the JMAP
| client's and the OIDC provider's, are asked about the same addresses here,
| so a second list cannot come back unnoticed.
*/

it('refuses the address in the jmap client and for an oidc provider alike', function (string $ip) {
    expect(HostGuard::isPublic($ip))->toBeFalse()
        ->and(OidcEndpointPolicy::refused($ip))->toBeTrue();
})->with([
    'loopback' => '127.0.0.1',
    'protocol assignments' => '192.0.0.8',
    'documentation' => '192.0.2.10',
    '6to4 relay' => '192.88.99.1',
    'benchmarking, low' => '198.18.0.1',
    'benchmarking, high' => '198.19.255.254',
    'multicast' => '224.0.0.1',
    'broadcast' => '255.255.255.255',
    'unspecified v6' => '::',
    'loopback v6' => '::1',
    'ipv4-compatible' => '::7f00:1',
    'ipv4-mapped, dotted' => '::ffff:127.0.0.1',
    'ipv4-mapped, hex' => '::ffff:7f00:1',
    'ipv4-mapped, written out' => '0:0:0:0:0:FFFF:7F00:0001',
    'ipv4-mapped public' => '::ffff:93.184.216.34',
    'ipv4-translated' => '::ffff:0:127.0.0.1',
    'nat64' => '64:ff9b::7f00:1',
    'nat64, dotted' => '64:ff9b::10.'.'0.0.1',
    'nat64 local' => '64:ff9b:1::1',
    'discard' => '100::1',
    'teredo' => '2001::1',
    'documentation v6' => '2001:db8::1',
    '6to4' => '2002:7f00:1::1',
    'documentation 3fff, low' => '3fff::1',
    'documentation 3fff, high' => '3fff:fff:ffff::1',
    'segment routing' => '5f00::1',
    'unique local' => 'fd00::1',
    'link-local' => 'fe80::1',
    'site-local' => 'fec0::1',
    'multicast v6' => 'ff02::1',
    'zone id' => 'fe80::1%eth0',
    'no address' => 'not-an-ip',
]);

it('lets a public address through in both', function (string $ip) {
    expect(HostGuard::isPublic($ip))->toBeTrue()
        ->and(OidcEndpointPolicy::refused($ip))->toBeFalse();
})->with([
    '93.184.216.34', '1.1.1.1', '100.63.255.255', '100.128.0.0', '192.0.1.1', '198.17.255.255', '198.20.0.0',
    '2606:2800:220:1::1', '2001:4860::1', '3fff:1000::1', '5eff::1', '5f01::1',
]);
