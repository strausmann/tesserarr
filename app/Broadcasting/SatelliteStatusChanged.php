<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A satellite is now online, stale, offline, waiting or revoked (task 22).
 * On `private-satellites` (`satellites.manage`) and on `private-status` (`status.view`). The payload is the id and the
 * state, nothing else: the page reloads the row it shows, with the fields the
 * server lists one by one (SatelliteView).
 */
final class SatelliteStatusChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $satelliteId,
        public readonly string $state,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        // The status page shows the satellites to `status.view` as well, so it hears them on its own channel.
        return [new PrivateChannel('satellites'), new PrivateChannel('status')];
    }

    public function broadcastAs(): string
    {
        return 'satellite.status.changed';
    }

    /** @return array{satellite_id: int, state: string} */
    public function broadcastWith(): array
    {
        return ['satellite_id' => $this->satelliteId, 'state' => $this->state];
    }
}
