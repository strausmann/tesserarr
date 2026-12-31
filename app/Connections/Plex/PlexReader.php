<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Plex;

use App\Connections\Connection;
use App\Connections\ConnectionAddress;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Connections\InvalidConnectionAddress;
use App\Connections\ProbeResult;
use App\Connections\Probes\GuardedGet;
use App\Connections\TransportFailure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * What Tesserarr reads from a Plex server (task 19): the libraries and the
 * folders they point at, `GET /library/sections` with the token in a header
 * (https://developer.plex.tv/pms/, "Get library sections"). Reading only. A
 * 401 marks the connection `reauth_required`; every other failure is a class,
 * never the words of the server.
 *
 * The catalogue of task 21 groups the libraries by server: byServer().
 */
final class PlexReader
{
    private const TITLE_MAX = 200;

    private const LOCATION_MAX = 4096;

    public function __construct(private readonly ConnectionTester $tester) {}

    /**
     * @return list<PlexLibrary>
     *
     * @throws PlexUnavailable
     */
    public function libraries(Connection $connection): array
    {
        try {
            $base = ConnectionAddress::parse($connection->base_url);
            $key = $connection->api_key;
        } catch (InvalidConnectionAddress) {
            throw new PlexUnavailable('invalid_address');
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws on read)
            $key = null;
        }
        if ($key === null || $key === '') {
            $this->tester->record($connection, ProbeResult::unauthorized('reauth_required'));

            throw new PlexUnavailable('reauth_required');
        }

        try {
            $response = GuardedGet::send($base.'/library/sections', [ConnectionKind::Plex->keyHeader() => $key]);
        } catch (ConnectionException $e) {
            throw new PlexUnavailable(TransportFailure::classOf($e));
        } catch (Throwable) {
            throw new PlexUnavailable('bad_response');
        }

        $status = $response->status();
        if ($status === 401) {
            $this->tester->record($connection, ProbeResult::unauthorized('reauth_required'));

            throw new PlexUnavailable('reauth_required');
        }
        if ($status >= 300 && $status < 400) {
            throw new PlexUnavailable('redirected');
        }
        if ($status < 200 || $status >= 300) {
            throw new PlexUnavailable('bad_status');
        }

        $body = $response->json();
        $directories = is_array($body) && is_array($body['MediaContainer'] ?? null) ? ($body['MediaContainer']['Directory'] ?? []) : null;
        if (! is_array($directories)) {
            throw new PlexUnavailable('bad_response');
        }

        $libraries = [];
        foreach ($directories as $directory) {
            if (! is_array($directory) || ! is_string($directory['key'] ?? null) || $directory['key'] === '' || strlen($directory['key']) > 20) {
                continue;
            }
            $locations = [];
            foreach (is_array($directory['Location'] ?? null) ? $directory['Location'] : [] as $location) {
                if (is_array($location) && is_string($location['path'] ?? null) && $location['path'] !== '' && strlen($location['path']) <= self::LOCATION_MAX) {
                    $locations[] = $location['path'];
                }
            }
            $libraries[] = new PlexLibrary(
                (int) $connection->getKey(),
                $directory['key'],
                mb_substr(self::title($directory['title'] ?? null), 0, self::TITLE_MAX),
                mb_substr(is_string($directory['type'] ?? null) ? $directory['type'] : '', 0, 32),
                $locations,
            );
        }

        return $libraries;
    }

    /**
     * Every Plex connection with its libraries, in the order of the connection list. A server
     * that cannot be read is a group with its error class and no libraries.
     *
     * @return list<array{connection: Connection, libraries: list<PlexLibrary>, error: string|null}>
     */
    public function byServer(): array
    {
        $groups = [];
        foreach (Connection::query()->where('kind', ConnectionKind::Plex->value)->orderByRaw('lower(name)')->get() as $connection) {
            try {
                $groups[] = ['connection' => $connection, 'libraries' => $this->libraries($connection), 'error' => null];
            } catch (PlexUnavailable $unavailable) {
                $groups[] = ['connection' => $connection, 'libraries' => [], 'error' => $unavailable->errorClass];
            }
        }

        return $groups;
    }

    /**
     * A title as shown: one line, no control character and nothing that turns the direction of the text around it.
     * The joiners a script or an emoji needs stay.
     */
    private static function title(mixed $title): string
    {
        if (! is_string($title)) {
            return '';
        }
        $spaced = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $title);

        return trim((string) preg_replace('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $spaced));
    }
}
