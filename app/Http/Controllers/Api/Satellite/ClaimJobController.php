<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\Satellite;

use App\Http\Controllers\Controller;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * A satellite asks for its next job (Spec 16.2, task 18).
 */
final class ClaimJobController extends Controller
{
    public function __construct(private readonly SatelliteJobs $jobs) {}

    /**
     * Fetch the next job.
     *
     * Gives the oldest queued job of the calling satellite to this call and to
     * no other (two fetches at once never get the same job); the job is then
     * claimed. Answers 204 when there is none. A claimed job that gets no result
     * within 5 minutes expires.
     */
    #[Endpoint(operationId: 'satellite.jobs.claim')]
    #[ResponseDoc(200, 'The job to run', examples: [['id' => 42, 'type' => 'probe', 'payload' => new \stdClass]])]
    public function __invoke(#[CurrentUser('sanctum')] Satellite $satellite): JsonResponse|Response
    {
        $this->jobs->expireStale($satellite);
        $job = $this->jobs->claim($satellite);

        if ($job === null) {
            return response()->noContent();
        }

        return response()->json([
            'id' => $job->id,
            'type' => $job->type->value,
            // An empty payload is an object on the wire, not a list.
            'payload' => $job->payload === [] ? new \stdClass : $job->payload,
        ]);
    }
}
