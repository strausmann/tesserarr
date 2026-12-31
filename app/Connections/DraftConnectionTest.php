<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use Illuminate\Contracts\Encryption\DecryptException;
use SensitiveParameter;

/**
 * Tests what has been typed, before it is stored (the save of a connection and
 * the button "Test connection" of its page). It goes through the one
 * ConnectionTester::probe(), so the limits are the ones of every test: 5 s to
 * connect, 10 s in all, no redirect, no proxy, a satellite for Syncthing.
 *
 * The key is the one typed. Without one, the stored key stands in, but only
 * for the address it was stored for: another scheme, host, port or path gets
 * none (the same rule as the save), so a stored key never travels to an address
 * the person chose a moment ago. The key is never part of an answer.
 */
class DraftConnectionTest
{
    public function __construct(private readonly ConnectionTester $tester) {}

    /**
     * @param  Connection|null  $existing  the stored connection the values belong to, none for a new one
     * @return ProbeResult|null null when there is nothing to ask: a Plex without a token yet (it gets one by signing in, which needs the stored connection)
     */
    public function run(?Connection $existing, ConnectionKind $kind, string $address, #[SensitiveParameter] ?string $typedKey, ?int $viaSatellite): ?ProbeResult
    {
        $key = $viaSatellite !== null ? null : ($typedKey ?? $this->storedKeyFor($existing, $address));
        if ($viaSatellite === null && $key === null && $kind->keyMayBeMissing()) {
            return null;
        }

        return $this->tester->probe(new Connection([
            'kind' => $kind,
            'base_url' => $address,
            'api_key' => $key,
            'via_satellite_id' => $viaSatellite,
        ]));
    }

    private function storedKeyFor(?Connection $existing, string $address): ?string
    {
        if ($existing === null || $existing->getRawOriginal('api_key') === null || ! ConnectionAddress::sameAddress($existing->base_url, $address)) {
            return null;
        }
        try {
            return $existing->api_key;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws on read)
            return null;
        }
    }
}
