<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\Satellite;

use App\Http\Controllers\Controller;
use App\Satellites\JobStatus;
use App\Satellites\ResultRefused;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;
use Closure;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A satellite's result for a job it claimed (Spec 16.2, task 18).
 */
final class SubmitResultController extends Controller
{
    /** The most a result may hold, as JSON. */
    public const MAX_RESULT_BYTES = 262144;

    public function __construct(private readonly SatelliteJobs $jobs) {}

    /**
     * Send the result of a job.
     *
     * Only for a job the calling satellite claimed. The job id is the
     * idempotency key: the same status again for a job that is finished
     * already answers 204 and changes nothing; another status answers 409; a
     * job of another satellite, or none, answers 404.
     */
    #[Endpoint(operationId: 'satellite.jobs.result')]
    #[PathParameter('job', 'The id of the job, as the claim answered it', type: 'integer', example: 42)]
    #[BodyParameter('status', 'How the job ended: done or failed', required: true, type: 'string', example: 'done')]
    #[BodyParameter('result', 'What the job found, at most 256 KiB as JSON; for a failed job `{"error": "<reason>"}`', required: false, type: 'object', example: ['ok' => true, 'roots' => ['tv']])]
    #[ResponseDoc(404, 'No such job for this satellite')]
    #[ResponseDoc(409, 'The job is not claimed, or finished with another status')]
    public function __invoke(Request $request, int $job, #[CurrentUser('sanctum')] Satellite $satellite): JsonResponse|Response
    {
        $valid = $request->validate([
            'status' => ['required', 'string', 'in:'.JobStatus::Done->value.','.JobStatus::Failed->value],
            'result' => ['nullable', 'array', $this->small()],
        ]);

        try {
            $this->jobs->finish(
                $satellite,
                $job,
                JobStatus::from((string) $valid['status']),
                is_array($valid['result'] ?? null) ? $valid['result'] : null,
            );
        } catch (ResultRefused $refused) {
            if ($refused->reason === ResultRefused::NOT_FOUND) {
                return response()->json(['message' => ResultRefused::NOT_FOUND], 404);
            }

            return response()->json(['message' => $refused->reason], 409);
        }

        return response()->noContent();
    }

    private function small(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (strlen((string) json_encode($value)) > self::MAX_RESULT_BYTES) {
                $fail('The result is too large.');
            }
        };
    }
}
