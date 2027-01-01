<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Oidc;

use App\Identity\ProviderBusy;
use App\Identity\ProviderSlots;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Strausmann\JmapClient\Discovery\PinnedHost;
use Strausmann\JmapClient\ResponseGuard;
use Throwable;

/**
 * Sends a request to an OIDC provider only to an address OidcEndpointPolicy
 * allows, and connects to exactly the address it checked (CURLOPT_RESOLVE),
 * so a second DNS answer cannot redirect it. Never through a proxy from the
 * environment. No redirects (each hop would
 * need its own check), a connect timeout of 5 s and 10 s in total, and at
 * most `tesserarr.oidc.max_response_bytes` of answer. Only so many wait for a
 * provider at once (ProviderSlots).
 */
final class GuardedOidcClient implements OidcHttpClient
{
    public function __construct(private readonly OidcEndpointPolicy $policy, private readonly ProviderSlots $slots = new ProviderSlots) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();
        try {
            return $this->slots->run(strtolower($uri->getHost()).':'.($uri->getPort() ?? 443), fn (): ResponseInterface => $this->send($request));
        } catch (ProviderBusy $busy) {
            throw new OidcTransportFailed($request, $busy->getMessage(), $busy);
        }
    }

    private function send(RequestInterface $request): ResponseInterface
    {
        try {
            ['host' => $host, 'port' => $port, 'ip' => $ip] = $this->policy->resolve((string) $request->getUri());
        } catch (ProviderAddressRefused $refused) {
            throw new OidcTransportFailed($request, $refused->getMessage(), $refused);
        }

        // Not decoded, not through a proxy, and no longer than the limit, counted on the bytes received.
        $limits = new ResponseGuard((int) config('tesserarr.oidc.max_response_bytes', 1048576));
        $client = new Client([
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::CONNECT_TIMEOUT => (float) config('tesserarr.oidc.connect_timeout', 5),
            RequestOptions::TIMEOUT => (float) config('tesserarr.oidc.timeout', 10),
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::VERIFY => true,
            // Guzzle 8 refuses CURLOPT_PROTOCOLS in the curl options (it sets
            // it itself from this option): with it, every request failed.
            RequestOptions::PROTOCOLS => ['https'],
            'curl' => [
                CURLOPT_RESOLVE => [self::resolveEntry($host, $port, $ip)],
            ],
        ] + $limits->options());

        try {
            return $client->send($request->withHeader('Accept-Encoding', 'identity'));
        } catch (Throwable $e) {
            // A transport error, a refused TLS certificate, an answer over the limit or encoded (ResponseGuard).
            throw new OidcTransportFailed($request, 'The OIDC provider could not be reached.', $e);
        }
    }

    /** The CURLOPT_RESOLVE entry that pins $host:$port to $ip ("host:port:address", an IPv6 address in brackets). */
    public static function resolveEntry(string $host, int $port, string $ip): string
    {
        return PinnedHost::entry($host, $port, [$ip]);
    }
}
