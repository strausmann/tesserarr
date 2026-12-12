<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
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
            $response = $this->http->timeout(JmapClient::TIMEOUT)
                ->connectTimeout(JmapClient::CONNECT_TIMEOUT)
                ->withoutRedirecting()
                ->acceptJson()
                ->asForm()
                ->withOptions($options)
                ->post($url, $form);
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
            $response = $this->http->timeout(JmapClient::TIMEOUT)
                ->connectTimeout(JmapClient::CONNECT_TIMEOUT)
                ->withoutRedirecting()
                ->acceptJson()
                ->asJson()
                ->withOptions($options)
                ->post($url, $body);
        } catch (ConnectionException) {
            throw new JmapConnectionFailed($step);
        }

        return [$response->status(), self::json($response)];
    }

    /** @param array<mixed> $json */
    public static function error(array $json): string
    {
        return is_string($json['error'] ?? null) ? $json['error'] : 'unknown';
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
