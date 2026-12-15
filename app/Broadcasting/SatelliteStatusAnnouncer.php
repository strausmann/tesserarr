<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use App\Satellites\Satellite;
use App\Satellites\SatelliteView;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Says when a satellite changes its state (task 22). A heartbeat knows the
 * state before and after and announces a change at once. A satellite that goes
 * silent writes nothing, so a sweep every minute (routes/console.php) compares
 * the state the clock gives now with the one it saw last, kept in the cache; the
 * first look only learns. The heartbeat keeps the same note, so a state is
 * announced once, whoever saw it first.
 *
 * The state is the one the page shows (SatelliteView::stateOf).
 */
final class SatelliteStatusAnnouncer
{
    public const CACHE_PREFIX = 'live.satellite-state.';

    public function __construct(private readonly Cache $cache) {}

    /** After a heartbeat was stored: $before is the state taken before it changed the row. */
    public function afterHeartbeat(Satellite $satellite, string $before): void
    {
        $after = SatelliteView::stateOf($satellite, now());
        $this->cache->forever(self::CACHE_PREFIX.$satellite->getKey(), $after);

        if ($after !== $before) {
            event(new SatelliteStatusChanged((int) $satellite->getKey(), $after));
        }
    }

    /** A change another code path made (registering, revoking): announce the state it left. */
    public function announce(Satellite $satellite): void
    {
        $state = SatelliteView::stateOf($satellite, now());
        $this->cache->forever(self::CACHE_PREFIX.$satellite->getKey(), $state);

        event(new SatelliteStatusChanged((int) $satellite->getKey(), $state));
    }

    /** @return int how many changes it announced */
    public function sweep(): int
    {
        $announced = 0;
        $now = now();

        Satellite::query()->whereNull('revoked_at')->get()->each(function (Satellite $satellite) use ($now, &$announced): void {
            $state = SatelliteView::stateOf($satellite, $now);
            $key = self::CACHE_PREFIX.$satellite->getKey();
            $known = $this->cache->get($key);
            $this->cache->forever($key, $state);

            if (is_string($known) && $known !== $state) {
                event(new SatelliteStatusChanged((int) $satellite->getKey(), $state));
                $announced++;
            }
        });

        return $announced;
    }
}
