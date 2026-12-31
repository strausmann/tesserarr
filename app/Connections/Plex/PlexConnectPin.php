<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Plex;

use App\Connections\Connection;
use App\Connections\ConnectionAddress;
use App\Connections\Probes\GuardedGet;
use App\Identity\Oidc\OidcHttpClient;
use App\Identity\Plex\PlexPinFlow;
use App\Mfa\LiveSession;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Psr7\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

/**
 * "Mit Plex anmelden" on a Plex connection (task 19): the PIN flow of plex.tv
 * (https://forums.plex.tv/t/authenticating-with-plex/609370) that ends in a
 * token for the server instead of a person's identity.
 *
 * 1. start(): `POST https://plex.tv/api/v2/pins` (`strong=true`) gives an id, a
 *    code and a lifetime; the person approves the code at app.plex.tv.
 * 2. poll(): `GET https://plex.tv/api/v2/pins/<id>?code=<code>` carries the
 *    `authToken` once approved.
 *
 * The PIN (id, code, the connection it is for, its end) lives in the session of
 * the browser that started it, once; a poll for another connection, another
 * pin id or after the lifetime plex.tv reported is refused without asking
 * plex.tv. The token is returned to the caller, who stores it encrypted; it is
 * in no answer, log line or exception of this class. Requests go through
 * OidcHttpClient (https only, a public address, no redirect, 5 s / 10 s).
 *
 * Plex recommends the JWT variant with a token of seven days; whether the token
 * this flow yields expires is measured on the test instance (task 25), and a
 * 401 later shows as `reauth_required`.
 */
final class PlexConnectPin
{
    private const SESSION_KEY = 'connections.plex_pin';

    private const MAX_LIFETIME = 3600;

    public function __construct(
        private readonly OidcHttpClient $http,
        private readonly PlexPinFlow $identity,
    ) {}

    /**
     * @return array{pin_id: int, auth_url: string, expires_in: int}
     *
     * @throws PlexUnavailable
     */
    public function start(Connection $connection): array
    {
        $body = $this->json($this->send(new HttpRequest('POST', $this->api('/pins'), $this->headers(['Content-Type' => 'application/x-www-form-urlencoded']), 'strong=true')));

        $id = $body['id'] ?? null;
        $code = $body['code'] ?? null;
        $in = $body['expiresIn'] ?? null;
        if (! is_int($id) || $id <= 0 || ! is_string($code) || preg_match('/^[A-Za-z0-9]{1,64}$/', $code) !== 1 || ! is_int($in) || $in <= 0) {
            throw new PlexUnavailable('bad_response');
        }

        $now = CarbonImmutable::now();
        $end = $now->addSeconds(min($in, self::MAX_LIFETIME));
        if (is_string($body['expiresAt'] ?? null)) {
            try {
                $reported = CarbonImmutable::parse($body['expiresAt']);
                $end = $reported < $end ? $reported : $end;
            } catch (Throwable) {
                // An unreadable date: expiresIn stands.
            }
        }

        app('request')->session()->put(self::SESSION_KEY, [
            'id' => $id, 'code' => $code, 'connection' => $connection->getKey(), 'expires_at' => $end->getTimestamp(),
            // What the PIN was issued for: the token is only stored for this very state of the connection.
            'base_url' => $connection->base_url, 'satellite' => $connection->via_satellite_id, 'key_set_at' => $this->stamp($connection),
        ]);

        return [
            'pin_id' => $id,
            'auth_url' => 'https://app.plex.tv/auth#?'.http_build_query([
                'clientID' => $this->identity->clientIdentifier(),
                'code' => $code,
                'context' => ['device' => ['product' => 'Tesserarr']],
            ], '', '&', PHP_QUERY_RFC3986),
            'expires_in' => max(1, $end->getTimestamp() - $now->getTimestamp()),
        ];
    }

    /**
     * Stores the token once the person approved the PIN: $store gets the locked connection and the token,
     * inside the transaction that has just checked the connection is still what the PIN was issued for.
     * False while nobody has approved.
     *
     * @param  Closure(Connection, string): void  $store
     *
     * @throws PlexPinRefused unknown, expired or used PIN, or the connection changed since the PIN was started
     * @throws PlexServerNotInAccount the server at the address is not a server of the account that signed in (PlexServerNotOwned: shared with it, not its own)
     * @throws PlexUnavailable
     */
    public function poll(Connection $connection, int $pinId, Closure $store): bool
    {
        $session = app('request')->session();
        $entry = $session->get(self::SESSION_KEY);
        if (! is_array($entry) || ($entry['id'] ?? null) !== $pinId || ($entry['connection'] ?? null) !== $connection->getKey()
            || ! is_string($entry['code'] ?? null) || ! is_int($entry['expires_at'] ?? null)) {
            throw new PlexPinRefused;
        }
        if (CarbonImmutable::now()->getTimestamp() >= $entry['expires_at']) {
            $session->forget(self::SESSION_KEY);

            throw new PlexPinRefused;
        }
        // Ask plex.tv nothing for a connection that is no longer the one the PIN was issued for.
        if (! $this->unchanged($entry, $connection)) {
            $session->forget(self::SESSION_KEY);

            throw new PlexPinRefused;
        }

        $answer = $this->json($this->send(new HttpRequest('GET', $this->api('/pins').'/'.$pinId.'?'.http_build_query(['code' => $entry['code']]), $this->headers())));
        $account = $answer['authToken'] ?? null;
        unset($answer);
        if (! is_string($account) || $account === '') {
            return false;
        }

        try {
            // Who answers at the address (asked without any token), and which token plex.tv gives for exactly that server.
            $token = $this->serverToken($account, $this->machineIdentifier($connection), $connection->base_url);
        } catch (PlexServerNotInAccount $refused) {
            // The approval is spent on a server that is not the account's: the PIN is not offered again.
            $session->forget(self::SESSION_KEY);
            cache()->add('connections.plex.pin.used.'.hash('sha256', $pinId.'|'.$entry['code']), true, self::MAX_LIFETIME + 60);

            throw $refused;
        } finally {
            $account = null;
        }

        // Two polls of one session can both read the PIN before either saves the session:
        // an atomic claim in the shared cache lets exactly one of them take the approval.
        $session->forget(self::SESSION_KEY);
        if (! cache()->add('connections.plex.pin.used.'.hash('sha256', $pinId.'|'.$entry['code']), true, self::MAX_LIFETIME + 60)) {
            throw new PlexPinRefused;
        }

        DB::transaction(function () use ($connection, $entry, $token, $store): void {
            LiveSession::lockActor();
            $locked = Connection::query()->whereKey($connection->getKey())->lockForUpdate()->first();
            if ($locked === null || ! $this->unchanged($entry, $locked)) {
                throw new PlexPinRefused;
            }
            $store($locked, $token);
        }, 3);

        return true;
    }

    /**
     * `GET <base_url>/identity` answers `{"MediaContainer":{"machineIdentifier":...}}` to anyone; no token goes along.
     *
     * @throws PlexServerNotInAccount an answer that is not a Plex server's
     * @throws PlexUnavailable the server does not answer
     */
    private function machineIdentifier(Connection $connection): string
    {
        try {
            $response = GuardedGet::send(rtrim($connection->base_url, '/').'/identity', []);
        } catch (Throwable) {
            // The message of a transport error names the address.
            throw new PlexUnavailable('connect_failed');
        }
        $id = $response->successful() ? ($response->json('MediaContainer.machineIdentifier')) : null;
        if (! is_string($id) || $id === '' || strlen($id) > 128) {
            throw new PlexServerNotInAccount;
        }

        return $id;
    }

    /**
     * The access token plex.tv holds for the server $machine, from the account's resources. The account token is sent to plex.tv only.
     *
     * The identity of a server is public and an unauthenticated `/identity` can be passed on by any host in between, so it
     * does not prove who answers at $baseUrl. What does: plex.tv itself lists the addresses of each server, and the
     * token is only taken for a server that has $baseUrl among them. For a server the account owns, that list is kept
     * by the owner of the Plex account, not by whoever edits the connection. A server another account shares with this one is
     * not taken: its list is kept by that other account. Only own servers of the signed-in account count.
     *
     * @throws PlexServerNotInAccount
     * @throws PlexServerNotOwned
     * @throws PlexUnavailable
     */
    private function serverToken(#[SensitiveParameter] string $account, string $machine, string $baseUrl): string
    {
        $list = $this->json($this->send(new HttpRequest('GET', $this->api('/resources').'?includeHttps=1', $this->headers(['X-Plex-Token' => $account]))));
        $shared = false;
        foreach ($list as $resource) {
            if (is_array($resource) && ($resource['clientIdentifier'] ?? null) === $machine
                && is_string($resource['provides'] ?? null) && in_array('server', explode(',', $resource['provides']), true)
                && $this->listsAddress($resource['connections'] ?? null, $baseUrl)) {
                // Strictly `true`: a missing or odd flag is not ownership.
                if (($resource['owned'] ?? null) !== true) {
                    $shared = true;

                    continue;
                }
                $token = $resource['accessToken'] ?? null;
                if (is_string($token) && $token !== '') {
                    return $token;
                }
            }
        }

        throw $shared ? new PlexServerNotOwned : new PlexServerNotInAccount;
    }

    /**
     * Whether one of the addresses plex.tv holds for a server ("connections": protocol, address, port, uri, relay) is $baseUrl
     * (same scheme, host and port). A relay of plex.tv is not an address of the server itself.
     */
    private function listsAddress(mixed $connections, string $baseUrl): bool
    {
        if (! is_array($connections)) {
            return false;
        }
        foreach ($connections as $entry) {
            if (! is_array($entry) || ($entry['relay'] ?? false) === true) {
                continue;
            }
            $candidates = [];
            if (is_string($entry['uri'] ?? null)) {
                $candidates[] = $entry['uri'];
            }
            if (is_string($entry['protocol'] ?? null) && is_string($entry['address'] ?? null) && is_int($entry['port'] ?? null)) {
                // plex.tv may give an IPv6 address bare ("2001:db8::1"); in an address it is written in brackets.
                $host = str_contains($entry['address'], ':') && ! str_starts_with($entry['address'], '[') ? '['.$entry['address'].']' : $entry['address'];
                $candidates[] = $entry['protocol'].'://'.$host.':'.$entry['port'];
            }
            foreach ($candidates as $candidate) {
                if (preg_match('/\A(https?):\/\/[^\/?#@\s\\\\]+\/?\z/i', $candidate) === 1 && ConnectionAddress::sameOrigin($candidate, $baseUrl)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $entry */
    private function unchanged(array $entry, Connection $now): bool
    {
        return is_string($entry['base_url'] ?? null) && ConnectionAddress::sameAddress($entry['base_url'], $now->base_url)
            && ($entry['satellite'] ?? null) === $now->via_satellite_id
            && ($entry['key_set_at'] ?? null) === $this->stamp($now);
    }

    private function stamp(Connection $connection): ?string
    {
        return $connection->api_key_set_at?->format('Y-m-d\TH:i:s.u');
    }

    /**
     * @param  array<string, string>  $more
     * @return array<string, string>
     */
    private function headers(array $more = []): array
    {
        return $more + [
            'Accept' => 'application/json',
            'X-Plex-Client-Identifier' => $this->identity->clientIdentifier(),
            'X-Plex-Product' => 'Tesserarr',
            'X-Plex-Version' => (string) config('app.version'),
        ];
    }

    private function api(string $path): string
    {
        return rtrim((string) config('tesserarr.plex.api_base', 'https://plex.tv/api/v2'), '/').$path;
    }

    private function send(HttpRequest $request): ResponseInterface
    {
        try {
            return $this->http->sendRequest($request);
        } catch (ClientExceptionInterface) {
            // The message of a transport error names the address.
            throw new PlexUnavailable('connect_failed');
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PlexUnavailable
     */
    private function json(ResponseInterface $response): array
    {
        $code = $response->getStatusCode();
        $decoded = $code >= 200 && $code < 300 ? json_decode((string) $response->getBody(), true) : null;
        if (! is_array($decoded)) {
            throw new PlexUnavailable('bad_status');
        }

        return $decoded;
    }
}
