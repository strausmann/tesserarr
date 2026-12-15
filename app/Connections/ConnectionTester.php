<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Broadcasting\ConnectionStatusChanged;
use App\Connections\Probes\PlexProbe;
use App\Connections\Probes\ProwlarrProbe;
use App\Connections\Probes\RadarrProbe;
use App\Connections\Probes\SonarrProbe;
use App\Connections\Probes\SyncthingProbe;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteDispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Tests a connection and keeps the result (task 19): the probe of its kind,
 * from this server, or for a Syncthing behind a satellite the job
 * `syncthing_check` (the satellite holds the key; the job names the address
 * only). The result is stored as `last_status` with the time of the check; a
 * Plex that answers 401 is also marked `reauth_required`, and stays so until a
 * good answer. A Plex that answers also gives the identifier of its server, which is stored with the result (task 22c).
 * A change of the state is announced (ConnectionStatusChanged,
 * task 22): the open status page follows without a reload.
 */
final class ConnectionTester
{
    /** A satellite fetches jobs every 5 seconds and the check itself takes up to 10. */
    public const SATELLITE_WAIT = 25;

    public function __construct(
        private readonly SatelliteDispatcher $dispatcher,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  Actor|null  $actor  who asked; an entry of the audit log is written when given
     */
    public function test(Connection $connection, ?Actor $actor = null, int $satelliteWaitSeconds = self::SATELLITE_WAIT): ProbeResult
    {
        $result = $this->probe($connection, $satelliteWaitSeconds);

        $this->keep($connection, $result);
        if ($actor !== null) {
            $this->audit->record(AuditAction::ConnectionTested, $actor, $connection, [
                'connection' => $connection->name,
                'kind' => $connection->kind->value,
                'state' => $result->state->value,
            ]);
        }

        return $result;
    }

    /**
     * Asks the service and keeps nothing: the same probe, the same limits (5 s to connect, 10 s in all, no redirect,
     * no proxy, a satellite for Syncthing) for a stored connection and for one that exists only as typed values
     * (DraftConnectionTest). No row is read or written.
     */
    public function probe(Connection $connection, int $satelliteWaitSeconds = self::SATELLITE_WAIT): ProbeResult
    {
        return $connection->via_satellite_id !== null
            ? $this->throughSatellite($connection, $satelliteWaitSeconds)
            : $this->probeFor($connection->kind)->probe($connection);
    }

    /** Stores a result that came from somewhere else than test(): a Plex reader that met a 401. */
    public function record(Connection $connection, ProbeResult $result): void
    {
        $this->keep($connection, $result);
    }

    private function probeFor(ConnectionKind $kind): ConnectionProbe
    {
        return match ($kind) {
            ConnectionKind::Sonarr => new SonarrProbe,
            ConnectionKind::Radarr => new RadarrProbe,
            ConnectionKind::Prowlarr => new ProwlarrProbe,
            ConnectionKind::Syncthing => new SyncthingProbe,
            ConnectionKind::Plex => new PlexProbe,
        };
    }

    private function throughSatellite(Connection $connection, int $waitSeconds): ProbeResult
    {
        $satellite = Satellite::query()->find($connection->via_satellite_id);
        if ($satellite === null || $satellite->isBlocked()) {
            return ProbeResult::unreachable('satellite_failed');
        }
        try {
            $base = ConnectionAddress::parse($connection->base_url);
        } catch (InvalidConnectionAddress) {
            return ProbeResult::unexpected('invalid_address');
        }

        $job = $this->dispatcher->run($satellite, JobType::SyncthingCheck, ['base_url' => $base], $waitSeconds);

        return match ($job->status) {
            JobStatus::Done => ProbeResult::fromArray($job->result),
            JobStatus::Failed => ProbeResult::unreachable('satellite_failed'),
            default => ProbeResult::unreachable('satellite_timeout'),
        };
    }

    private function storedReauth(Connection $connection): bool
    {
        $stored = DB::table('connections')->where('id', $connection->getKey())->value('last_status');

        return is_string($stored) && (json_decode($stored, true)['reauth_required'] ?? false) === true;
    }

    private function keep(Connection $connection, ProbeResult $result): void
    {
        // A 401 asks for a new sign-in; only a good answer (or a new sign-in, which clears the result) takes the
        // request back. An answer that says nothing about the token leaves it as it was.
        $reauth = false;
        if ($connection->kind === ConnectionKind::Plex && $result->state !== ProbeState::Ok) {
            $reauth = ($result->state === ProbeState::Unauthorized && $result->errorClass === 'reauth_required')
                || (($result->state !== ProbeState::Unauthorized) && $this->storedReauth($connection));
        }
        $status = $result->toArray() + ['reauth_required' => $reauth];
        $now = now();
        // The state this connection had before, for the announcement (the stored one: a test may run in another process).
        $before = $this->storedState($connection);

        $update = ['last_status' => json_encode($status, JSON_THROW_ON_ERROR), 'last_checked_at' => $now];
        // The identifier of a Plex server (task 22c) goes into the same conditional update, so it can only land on the
        // connection that was asked: an address changed during the test leaves it out with the status. Only a valid
        // one is written; no identifier (a failed test, a 401, a service without one) never clears the stored one.
        $identity = $result->serverIdentity;
        if ($connection->kind === ConnectionKind::Plex && $identity !== null) {
            $update['machine_identifier'] = $identity;
        }

        // Only while it is still the connection that was tested: a key or an address written
        // meanwhile belongs to a result that is not here yet, and the old answer must not hide that.
        $written = DB::table('connections')
            ->where('id', $connection->getKey())
            ->where('base_url', $connection->base_url)
            ->whereRaw('api_key_set_at is not distinct from ?', [$connection->api_key_set_at?->format('Y-m-d H:i:s')])
            // A move to another satellite at the same address leaves both of the above untouched.
            ->whereRaw('via_satellite_id is not distinct from ?', [$connection->via_satellite_id])
            ->update($update);

        if ($written === 1) {
            $connection->setAttribute('last_status', $status);
            $connection->setAttribute('last_checked_at', $now);
            if (isset($update['machine_identifier'])) {
                $connection->setAttribute('machine_identifier', $update['machine_identifier']);
            }
            $connection->syncOriginal();

            // Only a change is news (task 22); the first test of a connection counts as one.
            if ($before !== $result->state->value) {
                event(new ConnectionStatusChanged((int) $connection->getKey(), $result->state->value));
            }
        }
    }

    private function storedState(Connection $connection): ?string
    {
        $stored = DB::table('connections')->where('id', $connection->getKey())->value('last_status');
        $state = is_string($stored) ? (json_decode($stored, true)['state'] ?? null) : null;

        return is_string($state) ? $state : null;
    }
}
