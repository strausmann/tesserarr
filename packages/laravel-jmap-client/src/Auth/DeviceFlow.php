<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Carbon\CarbonImmutable;
use Closure;
use Strausmann\JmapClient\Exceptions\AuthorizationDenied;
use Strausmann\JmapClient\Exceptions\DeviceCodeExpired;
use Strausmann\JmapClient\Exceptions\MissingMailScope;
use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Strausmann\JmapClient\Url;

/**
 * The device authorization grant (RFC 8628, https://www.rfc-editor.org/rfc/rfc8628):
 * start() asks for a user code; the person opens the verification URI and
 * confirms; poll() asks the token endpoint, never before the interval the
 * server set has passed (§3.5), five seconds slower after `slow_down`, and
 * stops at `expired_token` or `access_denied`. No redirect URI is involved,
 * so it works behind any reverse proxy.
 */
final class DeviceFlow
{
    public const GRANT = 'urn:ietf:params:oauth:grant-type:device_code';

    /** RFC 8628 §3.2: five seconds when the server names no interval. */
    public const DEFAULT_INTERVAL = 5;

    public function __construct(private readonly TokenEndpoint $endpoint) {}

    public function start(AuthorizationServer $server, string $clientId, string $scope = MissingMailScope::SCOPE): DeviceAuthorization
    {
        if ($server->deviceAuthorizationEndpoint === null) {
            throw new OAuthFailed('device_flow_not_supported', 'the device sign-in');
        }

        [$status, $json] = $this->endpoint->post($server->deviceAuthorizationEndpoint, ['client_id' => $clientId, 'scope' => $scope], 'the device sign-in');
        if ($status !== 200) {
            throw new OAuthFailed(TokenEndpoint::error($json, $status), 'the device sign-in');
        }

        foreach (['device_code', 'user_code', 'verification_uri'] as $field) {
            if (! is_string($json[$field] ?? null) || $json[$field] === '') {
                throw new OAuthFailed('invalid_device_response', 'the device sign-in');
            }
        }
        // The verification pages are shown as links: absolute https only.
        $complete = $json['verification_uri_complete'] ?? null;
        if (! Url::isHttps($json['verification_uri']) || ($complete !== null && ! Url::isHttps($complete))) {
            throw new OAuthFailed('invalid_device_response', 'the device sign-in');
        }
        $interval = max(1, is_numeric($json['interval'] ?? null) ? (int) $json['interval'] : self::DEFAULT_INTERVAL);
        $expiresIn = is_numeric($json['expires_in'] ?? null) ? (int) $json['expires_in'] : 600;
        $now = CarbonImmutable::now();

        return new DeviceAuthorization(
            $json['device_code'],
            $json['user_code'],
            $json['verification_uri'],
            is_string($json['verification_uri_complete'] ?? null) ? $json['verification_uri_complete'] : null,
            $interval,
            $now->addSeconds($expiresIn),
            $now->addSeconds($interval),
        );
    }

    /**
     * One poll. Before the next allowed moment it answers "pending" without
     * asking the server.
     */
    public function poll(AuthorizationServer $server, string $clientId, DeviceAuthorization $authorization): DevicePoll
    {
        $now = CarbonImmutable::now();
        if ($now->gte($authorization->expiresAt)) {
            throw new DeviceCodeExpired;
        }
        if ($now->lt($authorization->nextPollAt)) {
            return DevicePoll::pending($authorization);
        }

        [$status, $json] = $this->endpoint->post($server->tokenEndpoint, [
            'grant_type' => self::GRANT,
            'device_code' => $authorization->deviceCode,
            'client_id' => $clientId,
        ], 'the device sign-in');

        if ($status === 200) {
            return DevicePoll::complete($authorization, TokenSet::fromResponse($json));
        }

        return match (TokenEndpoint::error($json, $status)) {
            'authorization_pending' => DevicePoll::pending($authorization->withNextPoll($authorization->interval)),
            'slow_down' => DevicePoll::pending($authorization->withNextPoll($authorization->interval + 5)),
            'expired_token' => throw new DeviceCodeExpired,
            'access_denied' => throw new AuthorizationDenied,
            default => throw new OAuthFailed(TokenEndpoint::error($json, $status), 'the device sign-in'),
        };
    }

    /**
     * Polls until the tokens come or the code expires, sleeping in between
     * (for a console command or a job; the web interface polls once per request).
     *
     * @param  Closure(int): void  $sleep  seconds
     */
    public function await(AuthorizationServer $server, string $clientId, DeviceAuthorization $authorization, Closure $sleep): TokenSet
    {
        while (true) {
            // Never past the expiry: there the poll ends the wait with DeviceCodeExpired.
            $next = $authorization->nextPollAt->min($authorization->expiresAt);
            $wait = (int) ceil(CarbonImmutable::now()->diffInSeconds($next, false));
            if ($wait > 0) {
                $sleep($wait);
            }
            $poll = $this->poll($server, $clientId, $authorization);
            if ($poll->tokens !== null) {
                return $poll->tokens;
            }
            $authorization = $poll->authorization;
        }
    }
}
