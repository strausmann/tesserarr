<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use App\Connections\Dto\QualityProfile;
use App\Connections\Dto\RootFolder;
use App\Connections\Dto\Tag;
use App\Connections\Probes\GuardedGet;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use LogicException;
use Throwable;

/**
 * What Tesserarr reads from Sonarr, Radarr and Prowlarr (task 20): root
 * folders, quality profiles and tags, one GET each through GuardedGet (key in
 * the X-Api-Key header, never in the address; 5 s to connect and 10 in all; no
 * redirect, no proxy; at most 1 MiB). Reading only.
 *
 *   Sonarr v4 and Radarr v5  GET /api/v3/rootfolder, /api/v3/qualityprofile, /api/v3/tag
 *   Prowlarr                 GET /api/v1/tag (it has no root folders and no quality profiles)
 *
 * The answer is read into explicit objects: a field that is not declared is not
 * kept, an entry that is not what the service sends is left out, a text is cut.
 * Every failure is a class of ProbeResult::ERROR_CLASSES (ArrRequestFailed),
 * never the words of the service or the text of a transport error.
 */
final class ArrReader
{
    private const MAX_ENTRIES = 1000;

    private const NAME_MAX = 200;

    private const PATH_MAX = 4096;

    public function __construct(private readonly ConnectionTester $tester) {}

    /**
     * @return list<RootFolder>
     *
     * @throws ArrRequestFailed
     */
    public function rootFolders(Connection $connection): array
    {
        $this->require($connection, ConnectionKind::Sonarr, ConnectionKind::Radarr);

        $folders = [];
        foreach ($this->list($connection, '/api/v3/rootfolder') as $entry) {
            if (! is_array($entry) || ! is_string($entry['path'] ?? null) || $entry['path'] === '' || strlen($entry['path']) > self::PATH_MAX) {
                continue;
            }
            $free = $entry['freeSpace'] ?? null;
            $folders[] = new RootFolder($entry['path'], is_int($free) && $free >= 0 ? $free : null);
        }

        return $folders;
    }

    /**
     * @return list<QualityProfile>
     *
     * @throws ArrRequestFailed
     */
    public function qualityProfiles(Connection $connection): array
    {
        $this->require($connection, ConnectionKind::Sonarr, ConnectionKind::Radarr);

        $profiles = [];
        foreach ($this->list($connection, '/api/v3/qualityprofile') as $entry) {
            $name = is_array($entry) ? $this->text($entry['name'] ?? null) : null;
            if ($name === null || ! is_int($entry['id'] ?? null)) {
                continue;
            }
            $profiles[] = new QualityProfile($entry['id'], $name);
        }

        return $profiles;
    }

    /**
     * @return list<Tag>
     *
     * @throws ArrRequestFailed
     */
    public function tags(Connection $connection): array
    {
        $this->require($connection, ConnectionKind::Sonarr, ConnectionKind::Radarr, ConnectionKind::Prowlarr);

        $path = $connection->kind === ConnectionKind::Prowlarr ? '/api/v1/tag' : '/api/v3/tag';
        $tags = [];
        foreach ($this->list($connection, $path) as $entry) {
            $label = is_array($entry) ? $this->text($entry['label'] ?? null) : null;
            if ($label === null || ! is_int($entry['id'] ?? null)) {
                continue;
            }
            $tags[] = new Tag($entry['id'], $label);
        }

        return $tags;
    }

    /** A call for a kind that has no such endpoint is a mistake in the caller, not a failure of the service. */
    private function require(Connection $connection, ConnectionKind ...$kinds): void
    {
        if (! in_array($connection->kind, $kinds, true)) {
            throw new LogicException('This read is not available for a '.$connection->kind->value.' connection.');
        }
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, self::NAME_MAX) : null;
    }

    /**
     * @return list<mixed>
     *
     * @throws ArrRequestFailed
     */
    private function list(Connection $connection, string $path): array
    {
        try {
            $base = ConnectionAddress::parse($connection->base_url);
        } catch (InvalidConnectionAddress) {
            throw new ArrRequestFailed('invalid_address');
        }
        try {
            $key = $connection->api_key;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws on read)
            $key = null;
        }
        if ($key === null || $key === '') {
            throw new ArrRequestFailed('no_key');
        }

        try {
            $response = GuardedGet::send($base.$path, [$connection->kind->keyHeader() => $key]);
        } catch (ConnectionException $e) {
            // cURL error 28 is a timeout of either kind; the message is only read for that, never passed on.
            throw new ArrRequestFailed(str_contains($e->getMessage(), 'cURL error 28') ? 'timeout' : 'connect_failed');
        } catch (Throwable) {
            throw new ArrRequestFailed('bad_response');
        }

        $status = $response->status();
        if ($status === 401) {
            $this->tester->record($connection, ProbeResult::unauthorized('unauthorized'));

            throw new ArrRequestFailed('unauthorized');
        }
        if ($status >= 300 && $status < 400) {
            throw new ArrRequestFailed('redirected');
        }
        if ($status < 200 || $status >= 300) {
            throw new ArrRequestFailed('bad_status');
        }

        $body = $response->json();
        if (! is_array($body) || ! array_is_list($body)) {
            throw new ArrRequestFailed('bad_response');
        }

        return array_slice($body, 0, self::MAX_ENTRIES);
    }
}
