<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * "Test all" moved on: one connection is being tested, or the run has ended. On `private-status` (`status.view`).
 * Sent through the queue, never from the click or from a step itself: a step is one short job, the worker serves the
 * other jobs between two of them, and the announcement is one more short job. Sending it in the request or in the step
 * would make both wait for Reverb, and a Reverb that does not answer would hold the click and every step until the
 * client gives up (config/broadcasting.php limits that to a second). The payload is two numbers; the page reloads the
 * progress and the rows.
 */
final class ConnectionTestProgress implements ShouldBroadcast
{
    public function __construct(
        public readonly int $done,
        public readonly int $total,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('status')];
    }

    public function broadcastAs(): string
    {
        return 'connection.test.progress';
    }

    /** @return array{done: int, total: int} */
    public function broadcastWith(): array
    {
        return ['done' => $this->done, 'total' => $this->total];
    }
}
