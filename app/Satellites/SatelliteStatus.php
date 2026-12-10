<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

use Carbon\CarbonInterface;

/**
 * How a satellite looks from here (Spec 16.2): `online` while its last
 * heartbeat is younger than 90 s (three of the 30 s it sends), `stale` from 90 s,
 * `offline` from 600 s or when it never reported, `revoked` once its token is
 * ended. Computed from the heartbeat and the clock, never stored, so a silent
 * satellite changes state without anything writing.
 */
final class SatelliteStatus
{
    public const ONLINE = 'online';

    public const STALE = 'stale';

    public const OFFLINE = 'offline';

    public const REVOKED = 'revoked';

    public const STALE_AFTER_SECONDS = 90;

    public const OFFLINE_AFTER_SECONDS = 600;

    /**
     * @return self::ONLINE|self::STALE|self::OFFLINE|self::REVOKED
     */
    public static function for(Satellite $satellite, CarbonInterface $now): string
    {
        if ($satellite->revoked_at !== null) {
            return self::REVOKED;
        }

        if ($satellite->last_seen_at === null) {
            return self::OFFLINE;
        }

        $silent = $satellite->last_seen_at->diffInSeconds($now, false);

        return match (true) {
            $silent >= self::OFFLINE_AFTER_SECONDS => self::OFFLINE,
            $silent >= self::STALE_AFTER_SECONDS => self::STALE,
            default => self::ONLINE,
        };
    }
}
