<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Strausmann\JmapClient\ResponseGuard;
use Illuminate\Http\Client\Response;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Exceptions\JmapConnectionFailed;
use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Strausmann\JmapClient\JmapClient;

/**
 * Form posts to the endpoints of an authorization server, with the guard,
 * the timeouts and the error code of the answer (RFC 6749 §5.2). The
 * error_description is never read.
 */
final class TokenEndpoint
{
    public function __construct(
        private readonly Factory $http,
        private readonly ?HostGuard $guard = null,
    ) {}

    /**
     * @param  array<string, string>  $form
     * @return array{int, array<mixed>} status and JSON body
     */
    public function post(string $url, array $form, string $step): array
    {
        $options = $this->guard?->check($url) ?? self::httpsOnly($url);
        try {
            $response = ResponseGuard::send(
                $this->http->timeout(JmapClient::TIMEOUT)
                    ->connectTimeout(JmapClient::CONNECT_TIMEOUT)
                    ->withoutRedirecting()
                    ->acceptJson()
                    ->asForm()
                    ->withOptions($options),
                static fn (PendingRequest $request) => $request->post($url, $form),
            );
        } catch (ConnectionException) {
            throw new JmapConnectionFailed($step);
        }

        return [$response->status(), self::json($response)];
    }

    /**
     * A JSON post (dynamic client registration, RFC 7591 §3.1).
     *
     * @param  array<string, mixed>  $body
     * @return array{int, array<mixed>}
     */
    public function postJson(string $url, array $body, string $step): array
    {
        $options = $this->guard?->check($url) ?? self::httpsOnly($url);
        try {
            $response = ResponseGuard::send(
                $this->http->timeout(JmapClient::TIMEOUT)
                    ->connectTimeout(JmapClient::CONNECT_TIMEOUT)
                    ->withoutRedirecting()
                    ->acceptJson()
                    ->asJson()
                    ->withOptions($options),
                static fn (PendingRequest $request) => $request->post($url, $body),
            );
        } catch (ConnectionException) {
            throw new JmapConnectionFailed($step);
        }

        return [$response->status(), self::json($response)];
    }

    /**
     * The reason of a failed answer: the OAuth error code when the body has an
     * `error` member (RFC 6749 §5.2, RFC 7591 §3.2.2), else, for an answer
     * that is not an OAuth error at all (a problem document of RFC 9457, an
     * HTML page of a proxy), the HTTP status as `http_<status>`. Neither
     * `detail`, `title` nor any other text of the server is used: it may name
     * an address, and it is not a stable code.
     *
     * @param  array<mixed>  $json
     */
    public static function error(array $json, int $status = 0): string
    {
        if (array_key_exists('error', $json)) {
            return is_string($json['error']) ? $json['error'] : 'unknown';
        }

        return $status >= 400 && $status <= 599 ? "http_{$status}" : 'unknown';
    }

    /** @return array<mixed> */
    private static function json(Response $response): array
    {
        $json = json_decode($response->body(), true);

        return is_array($json) ? $json : [];
    }

    /** @return array<string, mixed> */
    private static function httpsOnly(string $url): array
    {
        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new OAuthFailed('not_https', 'the endpoint');
        }

        return [];
    }
}
