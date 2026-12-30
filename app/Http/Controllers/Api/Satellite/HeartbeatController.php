<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\Satellite;

use App\Broadcasting\SatelliteStatusAnnouncer;
use App\Http\Controllers\Controller;
use App\Satellites\JobType;
use App\Satellites\Protocol;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;
use App\Satellites\SatelliteView;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The heartbeat of a satellite (Spec 16.2, task 18). Only for the token of a
 * satellite (`satellite.execute`).
 */
final class HeartbeatController extends Controller
{
    public function __construct(
        private readonly SatelliteJobs $jobs,
        private readonly SatelliteStatusAnnouncer $announcer,
    ) {}

    /**
     * Report that a satellite is alive.
     *
     * Sent every 30 seconds. Names the protocol version the satellite speaks,
     * its own version, what it can run (`capabilities`), the names of the roots
     * it has locally and the ids of the jobs it is working on or has finished
     * lately. A protocol version the central instance does not speak is answered
     * with 426 and the versions it does; the satellite then waits 15 minutes.
     * The job ids are only shown to the operator in 0.1.0.
     */
    #[Endpoint(operationId: 'satellite.heartbeat')]
    #[BodyParameter('protocol', 'The protocol version the satellite speaks; 1 in 0.1.0', required: true, type: 'integer', example: 1)]
    #[BodyParameter('version', 'The satellite\'s own version, at most 40 characters', required: true, type: 'string', example: '0.1.0')]
    #[BodyParameter('capabilities', 'The job types it can run: probe, index_scan, syncthing_check, syncthing_folders; unknown names are ignored', required: true, type: 'array', example: ['probe', 'index_scan'])]
    #[BodyParameter('roots', 'The names of the roots it has locally (never their paths)', required: true, type: 'array', example: ['tv'])]
    #[BodyParameter('active_job_ids', 'The ids of the jobs it is working on', required: true, type: 'array', example: [42])]
    #[BodyParameter('finished_job_ids', 'The ids of the jobs it finished lately', required: true, type: 'array', example: [41])]
    #[ResponseDoc(426, 'The protocol version is not supported', examples: [['supported' => [1]]])]
    public function __invoke(Request $request, #[CurrentUser('sanctum')] Satellite $satellite): JsonResponse|Response
    {
        $protocol = $request->validate(['protocol' => ['required', 'integer', 'min:0', 'max:32767']])['protocol'];

        // The state before this heartbeat, to announce a change (task 22).
        $before = SatelliteView::stateOf($satellite, now());

        $satellite->forceFill([
            'last_seen_at' => now(),
            'version' => is_string($request->input('version')) ? (mb_substr($request->input('version'), 0, 40) ?: null) : null,
            'protocol' => $protocol,
        ]);

        // Another version may send another shape: it is answered before the rest is read.
        if (! in_array($protocol, Protocol::SUPPORTED, true)) {
            $satellite->save();
            $this->announcer->afterHeartbeat($satellite, $before);

            return response()->json(['supported' => Protocol::SUPPORTED], 426);
        }

        $valid = $request->validate([
            'version' => ['required', 'string', 'max:40'],
            'capabilities' => ['present', 'array', 'max:20'],
            'capabilities.*' => ['string', 'max:40'],
            'roots' => ['present', 'array', 'max:50'],
            'roots.*' => ['string', 'max:120'],
            'active_job_ids' => ['present', 'array', 'max:200'],
            'active_job_ids.*' => ['integer', 'min:1'],
            'finished_job_ids' => ['present', 'array', 'max:200'],
            'finished_job_ids.*' => ['integer', 'min:1'],
        ]);

        // A capability this version does not know is ignored, not stored.
        $satellite->forceFill([
            'version' => $valid['version'],
            'capabilities' => array_values(array_intersect(JobType::values(), $valid['capabilities'])),
            // A name is shown to the operator: none with a control, format or direction character.
            'roots' => array_values(array_unique(array_filter($valid['roots'], static fn (string $name) => preg_match('/\p{C}/u', $name) === 0))),
            'active_job_ids' => array_values($valid['active_job_ids']),
            'finished_job_ids' => array_values($valid['finished_job_ids']),
        ])->save();

        $this->announcer->afterHeartbeat($satellite, $before);
        $this->jobs->expireStale($satellite);

        return response()->noContent();
    }
}
