<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

use Closure;

/**
 * Asks a satellite to do something and waits for the answer (Spec 16.2): queues
 * the job, then polls the table every 500 ms until the job is final. A job
 * nobody finished within the timeout is `expired` and returned as such; the
 * caller reads `status` and `result`. Used by the Syncthing check (task 19)
 * and by the targeted scan of one subtree (task 18a).
 *
 * The wait is a loop of one request: call it from a queue job or a short
 * action, never from a page that renders for a user.
 */
final class SatelliteDispatcher
{
    /** Milliseconds between two looks at the job. */
    public const POLL_MS = 500;

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /**
     * @param  (Closure(int): void)|null  $sleep  waits the given milliseconds; a test replaces it
     */
    public function __construct(
        private readonly SatelliteJobs $jobs,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function run(Satellite $satellite, JobType $type, array $payload, int $timeoutSeconds = 30): SatelliteJob
    {
        $job = $this->jobs->enqueue($satellite, $type, $payload);
        $deadline = microtime(true) + max(0, $timeoutSeconds);

        while (! $job->status->isFinal()) {
            if (microtime(true) >= $deadline) {
                $this->jobs->expire($job);

                return $job->refresh();
            }

            ($this->sleep)(self::POLL_MS);
            $job->refresh();
        }

        return $job;
    }
}
