<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;

/**
 * Claims a job as the satellite with the id in the first argument, as its claim
 * call does (App\Satellites\SatelliteJobs::claim). Answers the id of the job it
 * got, or null.
 */
final class ClaimJob implements RaceScenario
{
    public function __construct(private readonly SatelliteJobs $jobs) {}

    public function run(array $arguments): mixed
    {
        $satellite = Satellite::query()->findOrFail((int) $arguments[0]);

        return ['job' => $this->jobs->claim($satellite)?->id];
    }
}
