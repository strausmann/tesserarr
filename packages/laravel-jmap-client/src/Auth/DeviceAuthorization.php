<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Carbon\CarbonImmutable;
use SensitiveParameter;
use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Strausmann\JmapClient\Url;

/**
 * A device sign-in in progress (RFC 8628 §3.2): the code the person types in
 * at the verification URI, and when the next poll is allowed. The device
 * code is a secret of the client and never shown.
 */
final class DeviceAuthorization
{
    public function __construct(
        #[SensitiveParameter] public readonly string $deviceCode,
        public readonly string $userCode,
        public readonly string $verificationUri,
        public readonly ?string $verificationUriComplete,
        public readonly int $interval,
        public readonly CarbonImmutable $expiresAt,
        public readonly CarbonImmutable $nextPollAt,
    ) {}

    public function withNextPoll(int $interval): self
    {
        return new self($this->deviceCode, $this->userCode, $this->verificationUri, $this->verificationUriComplete, $interval, $this->expiresAt, CarbonImmutable::now()->addSeconds($interval));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'device_code' => $this->deviceCode,
            'user_code' => $this->userCode,
            'verification_uri' => $this->verificationUri,
            'verification_uri_complete' => $this->verificationUriComplete,
            'interval' => $this->interval,
            'expires_at' => $this->expiresAt->toIso8601String(),
            'next_poll_at' => $this->nextPollAt->toIso8601String(),
        ];
    }

    /**
     * A stored device sign-in. Its verification pages must be absolute https
     * URLs, as start() demanded; anything else is refused, not shown.
     *
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $complete = $data['verification_uri_complete'] ?? null;
        if (! Url::isHttps($data['verification_uri'] ?? null) || ($complete !== null && ! Url::isHttps($complete))) {
            throw new OAuthFailed('invalid_device_response', 'the device sign-in');
        }

        return new self(
            (string) ($data['device_code'] ?? ''),
            (string) ($data['user_code'] ?? ''),
            (string) ($data['verification_uri'] ?? ''),
            is_string($data['verification_uri_complete'] ?? null) ? $data['verification_uri_complete'] : null,
            (int) ($data['interval'] ?? DeviceFlow::DEFAULT_INTERVAL),
            CarbonImmutable::parse((string) ($data['expires_at'] ?? 'now')),
            CarbonImmutable::parse((string) ($data['next_poll_at'] ?? 'now')),
        );
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['deviceCode' => '[hidden]', 'userCode' => $this->userCode];
    }
}
