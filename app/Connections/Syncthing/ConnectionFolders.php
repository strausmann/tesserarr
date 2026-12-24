<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections\Syncthing;

use App\Connections\Connection;
use App\Connections\ConnectionAddress;
use App\Connections\ConnectionKind;
use App\Connections\InvalidConnectionAddress;
use App\Connections\ProbeResult;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteDispatcher;
use Illuminate\Contracts\Encryption\DecryptException;
use LogicException;

/**
 * The folders of a stored Syncthing connection (P14), from this server or, for a connection behind a satellite, by
 * the job `syncthing_folders` (the satellite holds the key; the job names the address only). Nothing is written: the
 * answer is not kept, the connection's status is not touched. Same shape as SyncthingFolderReader::read().
 */
final class ConnectionFolders
{
    /** A satellite fetches jobs every 5 seconds; its read may take up to 15 s for the status calls plus the list. */
    public const SATELLITE_WAIT = 40;

    public function __construct(
        private readonly SyncthingFolderReader $reader,
        private readonly SatelliteDispatcher $dispatcher,
    ) {}

    /** @return array<string, mixed> */
    public function of(Connection $connection): array
    {
        if ($connection->kind !== ConnectionKind::Syncthing) {
            throw new LogicException('Only a Syncthing connection has folders.');
        }
        if ($connection->via_satellite_id !== null) {
            return $this->throughSatellite($connection);
        }
        try {
            $key = $connection->api_key;
        } catch (DecryptException) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws on read)
            $key = null;
        }

        return $this->reader->read($connection->base_url, $key);
    }

    /** @return array<string, mixed> */
    private function throughSatellite(Connection $connection): array
    {
        $satellite = Satellite::query()->find($connection->via_satellite_id);
        if ($satellite === null || $satellite->isBlocked()) {
            return ['ok' => false, 'error_class' => 'satellite_failed'];
        }
        try {
            $base = ConnectionAddress::parse($connection->base_url);
        } catch (InvalidConnectionAddress) {
            return ['ok' => false, 'error_class' => 'invalid_address'];
        }

        $job = $this->dispatcher->run($satellite, JobType::SyncthingFolders, ['base_url' => $base], self::SATELLITE_WAIT);

        return match ($job->status) {
            JobStatus::Done => $this->checked($job->result),
            JobStatus::Failed => ['ok' => false, 'error_class' => 'satellite_failed'],
            default => ['ok' => false, 'error_class' => 'satellite_timeout'],
        };
    }

    /**
     * What a satellite sent is read again into the fixed shape: it is not trusted to have kept to it.
     *
     * @param  array<mixed>|null  $result
     * @return array<string, mixed>
     */
    private function checked(?array $result): array
    {
        if (! is_array($result)) {
            return ['ok' => false, 'error_class' => 'satellite_bad_result'];
        }
        if (($result['ok'] ?? null) === false) {
            $class = $result['error_class'] ?? null;

            return ['ok' => false, 'error_class' => is_string($class) && in_array($class, ProbeResult::ERROR_CLASSES, true) ? $class : 'satellite_bad_result'];
        }
        $folders = $result['folders'] ?? null;
        if (($result['ok'] ?? null) !== true || ! is_array($folders) || ! array_is_list($folders) || count($folders) > SyncthingFolderReader::MAX_FOLDERS) {
            return ['ok' => false, 'error_class' => 'satellite_bad_result'];
        }

        $clean = [];
        foreach ($folders as $f) {
            if (! is_array($f) || ! is_string($f['id'] ?? null) || ! is_string($f['label'] ?? null) || ! is_string($f['state'] ?? null)
                || ! in_array($f['state'], SyncthingFolderReader::STATES, true)) {
                return ['ok' => false, 'error_class' => 'satellite_bad_result'];
            }
            $clean[] = [
                'id' => mb_substr($f['id'], 0, 200),
                'label' => mb_substr($f['label'], 0, 200),
                'type' => is_string($f['type'] ?? null) && in_array($f['type'], ['sendreceive', 'sendonly', 'receiveonly', 'receiveencrypted'], true) ? $f['type'] : 'sendreceive',
                'paused' => ($f['paused'] ?? false) === true,
                'state' => $f['state'],
                'problem' => ($f['problem'] ?? false) === true,
                'need_bytes' => is_int($f['need_bytes'] ?? null) && $f['need_bytes'] >= 0 ? $f['need_bytes'] : null,
                'pull_errors' => is_int($f['pull_errors'] ?? null) && $f['pull_errors'] >= 0 ? $f['pull_errors'] : null,
            ];
        }

        return ['ok' => true, 'folders' => $clean, 'partial' => ($result['partial'] ?? false) === true, 'truncated' => ($result['truncated'] ?? false) === true];
    }
}
