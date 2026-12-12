<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One narrow, already decided job for one satellite (task 18). The id is the
 * idempotency key of its result.
 *
 * @property int $id
 * @property int $satellite_id
 * @property JobType $type
 * @property array<string, mixed> $payload
 * @property JobStatus $status
 * @property array<string, mixed>|null $result
 * @property Carbon|null $claimed_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['satellite_id', 'type', 'payload', 'status', 'result', 'claimed_at', 'finished_at'])]
final class SatelliteJob extends Model
{
    protected $table = 'satellite_jobs';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => JobType::class,
            'status' => JobStatus::class,
            'payload' => 'array',
            'result' => 'array',
            'claimed_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
