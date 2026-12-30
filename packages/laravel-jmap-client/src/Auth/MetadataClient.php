<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Strausmann\JmapClient\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Strausmann\JmapClient\Discovery\Challenge;
use Strausmann\JmapClient\Discovery\DiscoveredSession;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Exceptions\JmapConnectionFailed;
use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Strausmann\JmapClient\JmapClient;
use Strausmann\JmapClient\JmapSession;
use Strausmann\JmapClient\ResponseGuard;

/**
 * Finds the authorization server of a JMAP session and reads its metadata.
 *
 * The protected resource metadata (RFC 9728, https://www.rfc-editor.org/rfc/rfc9728)
 * is looked for in this order: the WWW-Authenticate header of the session
 * answer; an unauthenticated POST to the apiUrl, whose 401 carries the
 * challenge (Stalwart answers the session itself with 200 and no challenge);
 * /.well-known/oauth-protected-resource on the session host, with the path
 * of the session inserted (RFC 9728 §3.1) and without. An issuer named by a
 * PACC document is used directly.
 *
 * The server metadata comes from /.well-known/oauth-authorization-server
 * (RFC 8414 §3, https://www.rfc-editor.org/rfc/rfc8414), else from OpenID
 * Connect discovery; its `issuer` must equal the issuer asked for exactly.
 */
final class MetadataClient
{
    public function __construct(
        private readonly Factory $http,
        private readonly HostGuard $guard,
    ) {}

    /** The issuer of the authorization server that protects the session. */
    public function issuerFor(DiscoveredSession $found): string
    {
        if ($found->issuer !== null) {
            return $found->issuer;
        }

        $metadataUrl = $found->challenge?->resourceMetadata;
        if ($metadataUrl === null && $found->session !== null) {
            $metadataUrl = $this->challengeOfApi($found->session)?->resourceMetadata;
        }

        $candidates = $metadataUrl !== null ? [$metadataUrl] : self::wellKnownResourceUrls($found->sessionUrl);
        foreach ($candidates as $url) {
            $json = $this->getJson($url);
            $server = $json['authorization_servers'][0] ?? null;
            if (is_string($server) && $server !== '') {
                return $server;
            }
        }

        throw new OAuthFailed('no_authorization_server', 'the discovery');
    }

    public function authorizationServer(string $issuer): AuthorizationServer
    {
        foreach (self::metadataUrls($issuer) as $url) {
            $json = $this->getJson($url);
            if ($json === null) {
                continue;
            }
            $server = AuthorizationServer::fromArray($json);
            if ($server->issuer !== $issuer) {
                throw new OAuthFailed('issuer_mismatch', 'the metadata');
            }

            return $server;
        }

        throw new OAuthFailed('no_metadata', 'the metadata');
    }

    /** @return list<string> */
    public static function metadataUrls(string $issuer): array
    {
        $parts = parse_url($issuer);
        $origin = 'https://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = rtrim($parts['path'] ?? '', '/');

        return [
            $origin.'/.well-known/oauth-authorization-server'.$path,
            rtrim($issuer, '/').'/.well-known/openid-configuration',
        ];
    }

    /** @return list<string> */
    public static function wellKnownResourceUrls(string $sessionUrl): array
    {
        $parts = parse_url($sessionUrl);
        $origin = 'https://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = rtrim($parts['path'] ?? '', '/');

        return array_values(array_unique([
            $origin.'/.well-known/oauth-protected-resource'.$path,
            $origin.'/.well-known/oauth-protected-resource',
        ]));
    }

    private function challengeOfApi(JmapSession $session): ?Challenge
    {
        $url = $session->apiUrl;
        $options = $this->guard->check($url);
        try {
            $response = ResponseGuard::send(
                $this->http->timeout(JmapClient::TIMEOUT)
                    ->connectTimeout(JmapClient::CONNECT_TIMEOUT)
                    ->withoutRedirecting()
                    ->acceptJson()
                    ->withOptions($options),
                static fn (PendingRequest $request) => $request->post($url, ['using' => [JmapSession::CORE], 'methodCalls' => []]),
            );
        } catch (ConnectionException) {
            throw new JmapConnectionFailed('the challenge request');
        }

        return $response->status() === 401 ? Challenge::parse($response->header('WWW-Authenticate')) : null;
    }

    /** @return array<mixed>|null */
    private function getJson(string $url): ?array
    {
        $options = $this->guard->check($url);
        try {
            $response = ResponseGuard::send(
                $this->http->timeout(JmapClient::TIMEOUT)
                    ->connectTimeout(JmapClient::CONNECT_TIMEOUT)
                    ->withoutRedirecting()
                    ->acceptJson()
                    ->withOptions($options),
                static fn (PendingRequest $request) => $request->get($url),
            );
        } catch (ConnectionException) {
            throw new JmapConnectionFailed('the metadata request');
        }

        return self::json($response);
    }

    /** @return array<mixed>|null */
    private static function json(Response $response): ?array
    {
        if ($response->status() !== 200) {
            return null;
        }
        $json = json_decode($response->body(), true);

        return is_array($json) ? $json : null;
    }
}
