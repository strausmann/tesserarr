<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * "Test all" moved on: one connection is being tested, or the run has ended. On `private-status` (`status.view`).
 * Sent at once, not through the queue: the worker that runs the test is busy until the run ends, and a queued
 * announcement would arrive only then. The payload is two numbers; the page reloads the progress and the rows.
 */
final class ConnectionTestProgress implements ShouldBroadcastNow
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
