<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

use App\Satellites\Protocol;
use Closure;
use Psr\Log\LoggerInterface;

/**
 * The loop of a satellite (Spec 16.2, task 18, N13): it dials out to the
 * central instance, tells it that it is alive every 30 s, asks for a job every
 * 5 s, runs what it is given and sends the result. Nothing listens.
 *
 * How it behaves when the central instance does not answer well:
 * - 5xx, 429, no answer at all: wait with Backoff (1 s up to 60 s, jitter),
 *   count the failures in a row, start again at 1 s after one success;
 * - 401 or 403: the token is wrong or revoked; trying again quickly cannot
 *   help. Wait 15 minutes and log `satellite_unauthorized`;
 * - 426: the central instance does not speak this protocol. Wait 15 minutes
 *   and log `satellite_outdated`;
 * - a result the central instance no longer wants (404, 409: the job expired
 *   or is somebody else's) is dropped and logged, not retried;
 * - a result that could not be sent is kept and sent again before the next job
 *   (the job id makes sending twice harmless).
 *
 * The health file is written after each answered heartbeat and removed after a
 * heartbeat that failed. State is private and starts afresh in run(); the
 * clock and the pause are parameters so a test drives the loop without waiting.
 */
final class Agent
{
    public const HEARTBEAT_SECONDS = 30;

    public const CLAIM_SECONDS = 5;

    /** The wait after a 401, 403 or 426. */
    public const FATAL_WAIT_SECONDS = 900;

    /** How many finished job ids a heartbeat names. */
    private const FINISHED_REMEMBERED = 20;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var Closure(float): void */
    private readonly Closure $sleep;

    /** @var (Closure(): float)|null */
    private readonly ?Closure $random;

    private bool $stopped = false;

    /** Failed contacts in a row. */
    private int $failures = 0;

    private float $pausedUntil = 0.0;

    /** Whether the last heartbeat was answered; a job is asked for only then. */
    private bool $alive = false;

    /** @var array<int, JobOutcome> jobs run whose result the central instance has not taken yet */
    private array $unsent = [];

    /** @var list<int> */
    private array $finished = [];

    /**
     * @param  (Closure(): float)|null  $clock  seconds, monotonic enough; null reads the system clock
     * @param  (Closure(float): void)|null  $sleep  waits that many seconds; null really sleeps
     * @param  (Closure(): float)|null  $random  jitter source for Backoff
     */
    public function __construct(
        private readonly CentralClient $central,
        private readonly JobRunner $runner,
        private readonly LocalRoots $roots,
        private readonly HealthFile $health,
        private readonly LoggerInterface $log,
        private readonly string $version,
        ?Closure $clock = null,
        ?Closure $sleep = null,
        ?Closure $random = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
        $this->random = $random;
    }

    /** Ends the loop after the current step (a signal handler calls it). */
    public function stop(): void
    {
        $this->stopped = true;
    }

    /**
     * @param  bool  $once  one heartbeat and one job fetch, then exit; 0 when both were answered
     * @return int the exit code
     */
    public function run(bool $once = false): int
    {
        $this->stopped = false;
        $this->failures = 0;
        $this->pausedUntil = 0.0;
        $this->alive = false;

        $beatDue = 0.0;
        $claimDue = 0.0;

        while (! $this->stopped) {
            $now = ($this->clock)();

            if ($now >= $this->pausedUntil) {
                if ($now >= $beatDue) {
                    $this->beat();
                    // After a failed heartbeat the next try comes when the pause ends, not after 30 s.
                    $beatDue = $this->alive ? ($this->clock)() + self::HEARTBEAT_SECONDS : $this->pausedUntil;
                }
                if ($this->alive && $now >= $claimDue) {
                    $this->fetch();
                    $claimDue = ($this->clock)() + self::CLAIM_SECONDS;
                }
            }

            if ($once) {
                return $this->alive && $this->failures === 0 ? 0 : 1;
            }

            $next = $this->alive ? min($beatDue, $claimDue) : $beatDue;
            ($this->sleep)(max(0.05, max($next, $this->pausedUntil) - ($this->clock)()));
        }

        // Stopped on purpose: the container is no longer "alive".
        $this->health->clear();

        return 0;
    }

    private function beat(): void
    {
        $reply = $this->central->heartbeat([
            'version' => $this->version,
            'protocol' => Protocol::SUPPORTED[0],
            'capabilities' => JobRunner::capabilities(),
            'roots' => $this->roots->names(),
            'active_job_ids' => array_keys($this->unsent),
            'finished_job_ids' => $this->finished,
        ]);

        $this->alive = $this->settle($reply, 'heartbeat');
        $this->alive ? $this->health->mark() : $this->health->clear();
    }

    private function fetch(): void
    {
        // A result still on its way goes first; no new job until it is taken.
        foreach ($this->unsent as $id => $outcome) {
            if (! $this->deliver($id, $outcome)) {
                return;
            }
        }

        $reply = $this->central->claim();
        if (! $this->settle($reply, 'claim')) {
            return;
        }
        if ($reply->status === 204) {
            return;
        }

        $job = $reply->json ?? [];
        $id = $job['id'] ?? null;
        $type = $job['type'] ?? null;
        $payload = $job['payload'] ?? [];
        if (! is_int($id) || ! is_string($type) || ! is_array($payload)) {
            $this->log->warning('satellite_bad_job');
            $this->pause($this->backoff());

            return;
        }

        $this->unsent[$id] = $this->runner->run($type, $payload, $id, fn () => $this->health->mark());
        $this->deliver($id, $this->unsent[$id]);
    }

    /** Sends one result; true when the central instance is done with it (taken, or no longer wanted). */
    private function deliver(int $id, JobOutcome $outcome): bool
    {
        $reply = $this->central->result($id, $outcome->status, $outcome->result);

        if (in_array($reply->status, [404, 409, 413, 422], true)) {
            // The job expired or is not ours any more, or the result is refused as it
            // stands: nothing a retry can fix, and one poison result must not block the loop.
            $this->log->warning('satellite_result_dropped', ['job' => $id, 'status' => $reply->status]);
            unset($this->unsent[$id]);

            return true;
        }

        if (! $this->settle($reply, 'result')) {
            return false;
        }

        unset($this->unsent[$id]);
        $this->finished = array_slice([...$this->finished, $id], -self::FINISHED_REMEMBERED);

        return true;
    }

    /**
     * Reads an answer: true when it was a success, otherwise sets the pause
     * and counts the failure.
     */
    private function settle(Reply $reply, string $call): bool
    {
        if ($reply->successful()) {
            $this->failures = 0;

            return true;
        }

        if ($reply->status === 401 || $reply->status === 403) {
            $this->log->error('satellite_unauthorized', ['call' => $call, 'status' => $reply->status]);
            $this->failures++;
            $this->pause(self::FATAL_WAIT_SECONDS);

            return false;
        }

        if ($reply->status === 426) {
            $this->log->error('satellite_outdated', ['call' => $call, 'supported' => $reply->json['supported'] ?? null]);
            $this->failures++;
            $this->pause(self::FATAL_WAIT_SECONDS);

            return false;
        }

        $this->failures++;
        $wait = $this->backoff();
        if ($reply->retryAfter !== null) {
            $wait = max($wait, min($reply->retryAfter, self::FATAL_WAIT_SECONDS));
        }
        $this->log->warning('satellite_central_unavailable', ['call' => $call, 'status' => $reply->status, 'retry_in' => $wait]);
        $this->pause($wait);

        return false;
    }

    private function backoff(): int
    {
        return Backoff::next(max(1, $this->failures), $this->random);
    }

    private function pause(int|float $seconds): void
    {
        $this->pausedUntil = ($this->clock)() + $seconds;
    }
}
