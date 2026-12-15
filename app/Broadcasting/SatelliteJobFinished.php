<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A job of a satellite ended: done, failed or expired (task 22). On
 * `private-satellites` (`satellites.manage`). Ids, the job type and the final
 * status; never the payload or the result of the job (they hold addresses).
 */
final class SatelliteJobFinished implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $satelliteId,
        public readonly int $jobId,
        public readonly string $type,
        public readonly string $status,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('satellites')];
    }

    public function broadcastAs(): string
    {
        return 'satellite.job.finished';
    }

    /** @return array{satellite_id: int, job_id: int, type: string, status: string} */
    public function broadcastWith(): array
    {
        return ['satellite_id' => $this->satelliteId, 'job_id' => $this->jobId, 'type' => $this->type, 'status' => $this->status];
    }
}
