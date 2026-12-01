<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Strausmann\JmapClient\Exceptions\MissingMailScope;
use Strausmann\JmapClient\Exceptions\OAuthFailed;

/**
 * Dynamic client registration (RFC 7591, https://www.rfc-editor.org/rfc/rfc7591)
 * of a public client: no secret, token_endpoint_auth_method `none`, PKCE
 * where a redirect is used. Stalwart encodes the registration in the
 * client_id and stores nothing.
 */
final class ClientRegistrar
{
    public function __construct(private readonly TokenEndpoint $endpoint) {}

    /** @param list<string> $redirectUris */
    public function register(AuthorizationServer $server, string $clientName, array $redirectUris = []): string
    {
        if ($server->registrationEndpoint === null) {
            throw new OAuthFailed('registration_not_supported', 'the registration');
        }

        $grants = $redirectUris === [] ? [DeviceFlow::GRANT, 'refresh_token'] : ['authorization_code', 'refresh_token'];
        $body = [
            'client_name' => $clientName,
            'grant_types' => $grants,
            'token_endpoint_auth_method' => 'none',
            'scope' => MissingMailScope::SCOPE,
        ];
        if ($redirectUris !== []) {
            $body['redirect_uris'] = $redirectUris;
            $body['response_types'] = ['code'];
        }

        [$status, $json] = $this->endpoint->postJson($server->registrationEndpoint, $body, 'the registration');
        $clientId = $json['client_id'] ?? null;
        if (! in_array($status, [200, 201], true) || ! is_string($clientId) || $clientId === '') {
            throw new OAuthFailed($status >= 400 ? TokenEndpoint::error($json) : 'invalid_registration', 'the registration');
        }

        return $clientId;
    }
}
