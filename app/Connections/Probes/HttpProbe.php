<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Probes;

use App\Connections\Connection;
use App\Connections\ConnectionAddress;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionProbe;
use App\Connections\InvalidConnectionAddress;
use App\Connections\ProbeResult;
use App\Connections\TransportFailure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use Throwable;

/**
 * The base of the probes (task 19): a GET of the version endpoint through
 * GuardedGet (key in a header, 5 s to connect and 10 in all, no redirect, no
 * proxy, at most 1 MiB). Whatever comes back becomes a
 * ProbeResult: the state from the status code, the version only if it looks
 * like one, a class from a fixed list for everything else. A transport error
 * is told apart (timeout or not), never quoted: its message carries the
 * address and sometimes headers.
 *
 * It reads no database: the satellite's Syncthing check uses it too.
 */
abstract class HttpProbe implements ConnectionProbe
{
    abstract protected function kind(): ConnectionKind;

    public function probe(Connection $connection): ProbeResult
    {
        try {
            $key = $connection->api_key;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws on read)
            // The APP_KEY changed since the key was stored: there is no key to send.
            return $this->noKey();
        }

        return $this->check($connection->base_url, $key);
    }

    public function check(string $baseUrl, #[SensitiveParameter] ?string $key): ProbeResult
    {
        try {
            $base = ConnectionAddress::parse($baseUrl);
        } catch (InvalidConnectionAddress) {
            return ProbeResult::unexpected('invalid_address');
        }
        if ($key === null || $key === '') {
            return $this->noKey();
        }

        $kind = $this->kind();
        $started = hrtime(true);
        try {
            $response = GuardedGet::send($base.$kind->versionPath(), [$kind->keyHeader() => $key]);
        } catch (ConnectionException $e) {
            // The number of the cURL error is read, never the message (TransportFailure).
            return ProbeResult::unreachable(TransportFailure::classOf($e));
        } catch (Throwable) {
            return ProbeResult::unexpected('bad_response');
        }
        $latency = (int) round((hrtime(true) - $started) / 1_000_000);

        return $this->read($response, $latency);
    }

    protected function noKey(): ProbeResult
    {
        return ProbeResult::unauthorized($this->kind()->keyMayBeMissing() ? 'reauth_required' : 'no_key');
    }

    protected function read(Response $response, int $latency): ProbeResult
    {
        $status = $response->status();
        $kind = $this->kind();

        if ($status === 401 || ($status === 403 && $kind->refusesWith403())) {
            return ProbeResult::unauthorized($kind === ConnectionKind::Plex ? 'reauth_required' : 'unauthorized', $latency);
        }
        if ($status === 403) {
            // Not a verdict on the key (that is 401): a rule in front of the service, or a user without the right.
            // Unexpected, so that a Plex that asked for a new sign-in keeps asking (ConnectionTester::keep()).
            return ProbeResult::unexpected('forbidden', $latency);
        }
        if ($status === 404) {
            return ProbeResult::unexpected('not_found', $latency);
        }
        if ($status === 502 || $status === 503 || $status === 504) {
            return ProbeResult::unexpected('bad_gateway', $latency);
        }
        if ($status >= 300 && $status < 400) {
            return ProbeResult::unexpected('redirected', $latency);
        }
        if ($status < 200 || $status >= 300) {
            return ProbeResult::unexpected('bad_status', $latency);
        }

        $version = $this->versionOf($response);

        return ProbeResult::isVersion($version) ? ProbeResult::ok((string) $version, $latency, $this->serverIdentityOf($response)) : ProbeResult::unexpected('bad_response', $latency);
    }

    /**
     * The identifier of the server as the service sends it, for a service that has one (Plex). The caller holds it to
     * what an identifier looks like and drops anything else; no probe writes it anywhere (it reads no database).
     */
    protected function serverIdentityOf(Response $response): mixed
    {
        return null;
    }

    /** The version as the service sends it; the caller holds it to what a version looks like. */
    protected function versionOf(Response $response): mixed
    {
        $body = $response->json();

        return is_array($body) ? ($body['version'] ?? null) : null;
    }
}
