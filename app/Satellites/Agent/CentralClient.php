<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites\Agent;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Strausmann\JmapClient\Exceptions\ResponseRefused;
use Strausmann\JmapClient\ResponseGuard;

/**
 * The satellite's calls to the central instance (Spec 16.2, task 18).
 *
 * - The token is sent as `Authorization: Bearer` and nowhere else: not in the
 *   URL, not in a log line, not in a message.
 * - Timeouts of N13: 5 s to connect, 15 s in all.
 * - Certificates are always checked. The only choice is a CA bundle of the
 *   operator (`verify` names the file); there is no way to switch checking off.
 * - Redirects are not followed, and no proxy from the environment is used: the
 *   token is only ever sent to the address the operator named.
 * - An answer larger than MAX_ANSWER, or encoded, is not read (ResponseGuard).
 *
 * A call never throws: a failure to connect is a Reply with status 0.
 */
final class CentralClient
{
    public const CONNECT_TIMEOUT = 5;

    public const TIMEOUT = 15;

    /** The largest answer read: a job and its payload are a few kilobytes. */
    public const MAX_ANSWER = 1_048_576;

    public function __construct(
        private readonly Factory $http,
        private readonly AgentSettings $settings,
        private readonly string $version,
    ) {}

    /** @param array<string, mixed> $body */
    public function heartbeat(array $body): Reply
    {
        return $this->send('/api/v1/satellite/heartbeat', $body);
    }

    public function claim(): Reply
    {
        return $this->send('/api/v1/satellite/jobs/claim', []);
    }

    /** @param array<string, mixed> $result */
    public function result(int $jobId, string $status, array $result): Reply
    {
        return $this->send("/api/v1/satellite/jobs/{$jobId}/result", ['status' => $status, 'result' => $result === [] ? new \stdClass : $result]);
    }

    /**
     * One batch of the folders of a scan (task 18a); a body of up to 1 MiB.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    public function indexBatch(int $jobId, int $batchNo, array $entries, bool $final): Reply
    {
        return $this->send("/api/v1/satellite/jobs/{$jobId}/index-batch", ['batch_no' => $batchNo, 'final' => $final, 'entries' => $entries]);
    }

    /** @param array<string, mixed> $body */
    private function send(string $path, array $body): Reply
    {
        try {
            $response = ResponseGuard::send(
                $this->request(),
                fn (PendingRequest $request) => $request->post($this->settings->centralUrl.$path, $body === [] ? new \stdClass : $body),
                self::MAX_ANSWER,
            );
        } catch (ConnectionException|ResponseRefused) {
            // An answer that is too large or encoded is not read: the call failed.
            return Reply::unreachable();
        }

        $json = $response->json();
        $retryAfter = $response->header('Retry-After');

        return new Reply(
            $response->status(),
            is_array($json) ? $json : null,
            ctype_digit($retryAfter) ? (int) $retryAfter : null,
        );
    }

    /** The request every call is made with; public so a test can read its options. */
    public function request(): PendingRequest
    {
        return $this->http->asJson()
            ->acceptJson()
            ->withUserAgent('Tesserarr-Satellite/'.$this->version)
            ->withToken($this->settings->token)
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT)
            ->withoutRedirecting()
            ->withOptions(['verify' => $this->settings->caFile ?? true]);
    }
}
