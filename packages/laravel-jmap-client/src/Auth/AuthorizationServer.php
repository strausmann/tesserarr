<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Strausmann\JmapClient\Url;

/** The metadata of an authorization server (RFC 8414 §2), as far as this package uses it. */
final class AuthorizationServer
{
    /**
     * @param  list<string>  $grantTypes
     * @param  list<string>  $codeChallengeMethods
     * @param  list<string>  $scopes
     */
    public function __construct(
        public readonly string $issuer,
        public readonly string $tokenEndpoint,
        public readonly ?string $authorizationEndpoint = null,
        public readonly ?string $deviceAuthorizationEndpoint = null,
        public readonly ?string $registrationEndpoint = null,
        public readonly ?string $revocationEndpoint = null,
        public readonly array $grantTypes = [],
        public readonly array $codeChallengeMethods = [],
        public readonly array $scopes = [],
    ) {}

    /** @param array<mixed> $json */
    public static function fromArray(array $json): self
    {
        $string = fn (string $key): ?string => is_string($json[$key] ?? null) && $json[$key] !== '' ? $json[$key] : null;
        // Every endpoint is called, and the authorization endpoint is where the
        // browser is sent: absolute https only, or the metadata is refused.
        foreach (['issuer', 'token_endpoint', 'authorization_endpoint', 'device_authorization_endpoint', 'registration_endpoint', 'revocation_endpoint'] as $key) {
            if ($string($key) !== null && ! Url::isHttps($json[$key])) {
                throw new OAuthFailed('invalid_metadata', 'the metadata');
            }
        }
        $list = fn (string $key): array => is_array($json[$key] ?? null) ? array_values(array_filter($json[$key], 'is_string')) : [];

        $issuer = $string('issuer');
        $token = $string('token_endpoint');
        if ($issuer === null || $token === null) {
            throw new OAuthFailed('invalid_metadata', 'the metadata');
        }

        return new self(
            $issuer,
            $token,
            $string('authorization_endpoint'),
            $string('device_authorization_endpoint'),
            $string('registration_endpoint'),
            $string('revocation_endpoint'),
            $list('grant_types_supported'),
            $list('code_challenge_methods_supported'),
            $list('scopes_supported'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'issuer' => $this->issuer,
            'token_endpoint' => $this->tokenEndpoint,
            'authorization_endpoint' => $this->authorizationEndpoint,
            'device_authorization_endpoint' => $this->deviceAuthorizationEndpoint,
            'registration_endpoint' => $this->registrationEndpoint,
            'revocation_endpoint' => $this->revocationEndpoint,
            'grant_types_supported' => $this->grantTypes,
            'code_challenge_methods_supported' => $this->codeChallengeMethods,
            'scopes_supported' => $this->scopes,
        ];
    }

    public function supportsDeviceFlow(): bool
    {
        return $this->deviceAuthorizationEndpoint !== null
            && ($this->grantTypes === [] || in_array(DeviceFlow::GRANT, $this->grantTypes, true));
    }

    public function supportsAuthorizationCode(): bool
    {
        return $this->authorizationEndpoint !== null
            && ($this->grantTypes === [] || in_array('authorization_code', $this->grantTypes, true));
    }
}
