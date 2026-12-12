<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;
use App\Satellites\SatelliteRegistrar;
use App\Satellites\SatelliteRequestRefused;
use App\Satellites\SatelliteView;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Registering, probing and revoking satellites from the interface (session
 * path; the page itself is Admin\SatelliteController). All need
 * `satellites.manage`; registering also needs a fresh second factor, like any
 * API token (ConfirmationProof, `issue_token`).
 *
 * Registering answers with the token once, `Cache-Control: no-store`; it is
 * not flashed, not stored in the session and not logged.
 */
final class SatelliteController extends Controller
{
    public function __construct(
        private readonly SatelliteRegistrar $registrar,
        private readonly SatelliteJobs $jobs,
        private readonly AuditLogger $audit,
        private readonly ConnectionInterface $db,
    ) {}

    public function store(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $valid = $request->validate(['name' => ['required', 'string', 'max:'.SatelliteRegistrar::NAME_MAX]]);

        try {
            $issued = $this->registrar->register(Actor::user($user), (string) $valid['name']);
        } catch (SatelliteRequestRefused $refused) {
            throw ValidationException::withMessages(['name' => __('satellites.name.'.($refused->reason === SatelliteRequestRefused::NAME_TAKEN ? 'taken' : 'invalid'))]);
        }

        return response()->json([
            'satellite' => SatelliteView::one($issued->satellite, now()),
            'plain_text' => $issued->plainTextToken,
        ], 201)->header('Cache-Control', 'no-store, private');
    }

    /**
     * Sends a probe job: harmless, it only asks the satellite to answer. The
     * answer is the job as queued (or as failed, when the satellite cannot run
     * it yet); the page reads the result from the list.
     */
    public function probe(int $satellite, #[CurrentUser] User $user): JsonResponse
    {
        $found = Satellite::query()->findOrFail($satellite);

        if ($found->isBlocked()) {
            return response()->json(['message' => 'satellite_revoked'], 409);
        }

        $job = $this->db->transaction(function () use ($found, $user) {
            $job = $this->jobs->enqueue($found, JobType::Probe, []);
            $this->audit->record(AuditAction::SatelliteProbeSent, Actor::user($user), $found, ['satellite' => $found->name, 'job' => $job->id]);

            return $job;
        }, 3);

        return response()->json(['job' => ['id' => $job->id, 'status' => $job->status->value]], 202);
    }

    public function destroy(int $satellite, #[CurrentUser] User $user): Response
    {
        $this->registrar->revoke(Actor::user($user), Satellite::query()->findOrFail($satellite));

        return response()->noContent();
    }
}
