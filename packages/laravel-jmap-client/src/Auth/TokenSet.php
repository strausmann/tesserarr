<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Carbon\CarbonImmutable;
use SensitiveParameter;
use Strausmann\JmapClient\Exceptions\MissingMailScope;
use Strausmann\JmapClient\Exceptions\OAuthFailed;

/**
 * An access token and the refresh token that renews it. The tokens never
 * show in a dump or a log line (__debugInfo, SensitiveParameter).
 */
final class TokenSet
{
    public function __construct(
        #[SensitiveParameter] public readonly string $accessToken,
        #[SensitiveParameter] public readonly ?string $refreshToken,
        public readonly ?CarbonImmutable $expiresAt,
        public readonly ?string $scope = null,
    ) {}

    /**
     * A successful token response (RFC 6749 §5.1). A response without a new
     * refresh token keeps the one it renewed; a granted scope without the
     * mail scope is refused (RFC 6749 §3.3: the server may grant less).
     *
     * @param  array<mixed>  $json
     */
    public static function fromResponse(array $json, #[SensitiveParameter] ?string $previousRefreshToken = null): self
    {
        $access = $json['access_token'] ?? null;
        if (! is_string($access) || $access === '') {
            throw new OAuthFailed('invalid_token_response', 'the token request');
        }
        $refresh = is_string($json['refresh_token'] ?? null) && $json['refresh_token'] !== '' ? $json['refresh_token'] : $previousRefreshToken;
        $expires = is_numeric($json['expires_in'] ?? null) ? CarbonImmutable::now()->addSeconds((int) $json['expires_in']) : null;
        $scope = is_string($json['scope'] ?? null) ? $json['scope'] : null;
        if ($scope !== null && ! in_array(MissingMailScope::SCOPE, preg_split('/\s+/', trim($scope)) ?: [], true)) {
            throw new MissingMailScope;
        }

        return new self($access, $refresh, $expires, $scope);
    }

    /** True when the access token is gone in less than $seconds (or is gone). */
    public function expiresWithin(int $seconds): bool
    {
        return $this->expiresAt !== null && $this->expiresAt->lte(CarbonImmutable::now()->addSeconds($seconds));
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['accessToken' => '[hidden]', 'refreshToken' => '[hidden]', 'expiresAt' => (string) $this->expiresAt?->toIso8601String()];
    }
}
