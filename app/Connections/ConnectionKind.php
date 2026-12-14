<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

/**
 * The kinds of service Tesserarr connects to (task 19): what it reads from
 * each, the endpoint a probe asks and the header the key travels in. Plex
 * comes first: it is the one that decides what exists (the order of the cards
 * on the connections page).
 */
enum ConnectionKind: string
{
    case Plex = 'plex';
    case Sonarr = 'sonarr';
    case Radarr = 'radarr';
    case Prowlarr = 'prowlarr';
    case Syncthing = 'syncthing';

    /** The endpoint a probe reads, below the address of the connection. */
    public function versionPath(): string
    {
        return match ($this) {
            self::Sonarr, self::Radarr => '/api/v3/system/status',
            self::Prowlarr => '/api/v1/system/status',
            self::Syncthing => '/rest/system/version',
            self::Plex => '/',
        };
    }

    /** The header the key travels in (never the address). */
    public function keyHeader(): string
    {
        return match ($this) {
            self::Sonarr, self::Radarr, self::Prowlarr => 'X-Api-Key',
            self::Syncthing => 'X-API-Key',
            self::Plex => 'X-Plex-Token',
        };
    }

    /** Whether the service answers 403 (not 401) to a key it does not know. */
    public function refusesWith403(): bool
    {
        return $this === self::Syncthing;
    }

    /** Only Syncthing is reached through a satellite (the key stays there). */
    public function viaSatellite(): bool
    {
        return $this === self::Syncthing;
    }

    /** Plex gets its key through the sign-in, so a Plex without a key is a normal state. */
    public function keyMayBeMissing(): bool
    {
        return $this === self::Plex;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $kind) => $kind->value, self::cases());
    }
}
