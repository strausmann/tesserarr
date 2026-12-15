<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The result of testing a connection is another state than before (task 22).
 * On `private-status` (`status.view`). The id and the state (ProbeState); no
 * address, no key, no error text: the page reloads its rows (ConnectionView).
 */
final class ConnectionStatusChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $connectionId,
        public readonly string $state,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('status')];
    }

    public function broadcastAs(): string
    {
        return 'connection.status.changed';
    }

    /** @return array{connection_id: int, state: string} */
    public function broadcastWith(): array
    {
        return ['connection_id' => $this->connectionId, 'state' => $this->state];
    }
}
