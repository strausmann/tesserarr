<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Strausmann\JmapClient\Exceptions\AuthorizationDenied;
use Strausmann\JmapClient\Exceptions\MissingMailScope;
use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Strausmann\JmapClient\Url;

/**
 * The authorization code grant with PKCE S256 (RFC 6749 §4.1, RFC 7636,
 * https://www.rfc-editor.org/rfc/rfc7636) for a client the mail server's
 * administrator registered with an https redirect URI. The redirect handler
 * belongs to the application; this class builds the URL and redeems the
 * code, checking the state in constant time.
 */
final class AuthorizationCodeFlow
{
    public function __construct(private readonly TokenEndpoint $endpoint) {}

    public function begin(AuthorizationServer $server, string $clientId, string $redirectUri, string $scope = MissingMailScope::SCOPE): AuthorizationRequest
    {
        if ($server->authorizationEndpoint === null) {
            throw new OAuthFailed('authorization_code_not_supported', 'the sign-in');
        }
        // The browser is sent there: absolute https only (also checked by AuthorizationServer::fromArray).
        if (! Url::isHttps($server->authorizationEndpoint)) {
            throw new OAuthFailed('invalid_metadata', 'the sign-in');
        }
        if ($server->codeChallengeMethods !== [] && ! in_array('S256', $server->codeChallengeMethods, true)) {
            throw new OAuthFailed('pkce_not_supported', 'the sign-in');
        }

        $state = self::random(32);
        $verifier = self::random(48);
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => $scope,
            'state' => $state,
            'code_challenge' => self::challenge($verifier),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
        $separator = str_contains($server->authorizationEndpoint, '?') ? '&' : '?';

        return new AuthorizationRequest($server->authorizationEndpoint.$separator.$query, $state, $verifier, $redirectUri);
    }

    /**
     * Redeems the code of the redirect.
     *
     * @param  array<string, mixed>  $query  the query of the redirect
     */
    public function complete(AuthorizationServer $server, string $clientId, AuthorizationRequest $request, array $query): TokenSet
    {
        $state = $query['state'] ?? null;
        if (! is_string($state) || ! hash_equals($request->state, $state)) {
            throw new OAuthFailed('state_mismatch', 'the sign-in');
        }
        $error = $query['error'] ?? null;
        if (is_string($error)) {
            throw $error === 'access_denied' ? new AuthorizationDenied : new OAuthFailed($error, 'the sign-in');
        }
        $code = $query['code'] ?? null;
        if (! is_string($code) || $code === '') {
            throw new OAuthFailed('missing_code', 'the sign-in');
        }

        [$status, $json] = $this->endpoint->post($server->tokenEndpoint, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $request->redirectUri,
            'client_id' => $clientId,
            'code_verifier' => $request->codeVerifier,
        ], 'the code exchange');
        if ($status !== 200) {
            throw new OAuthFailed(TokenEndpoint::error($json, $status), 'the code exchange');
        }

        return TokenSet::fromResponse($json);
    }

    /** RFC 7636 §4.2: BASE64URL(SHA256(verifier)). */
    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** @param int<1, max> $bytes */
    private static function random(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
