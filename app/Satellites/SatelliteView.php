<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Satellites;

use App\MediaShares\MediaShare;
use App\MediaShares\SiteType;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Satellites as the page shows them: the fields listed one by one, never the
 * serialised model. Built for several satellites at once, so the page needs a
 * fixed number of queries however many there are.
 *
 * `state` is `waiting` for a satellite that never sent a heartbeat (the
 * mockup's "Wartet auf erste Meldung"), otherwise what SatelliteStatus says.
 */
final class SatelliteView
{
    public const WAITING = 'waiting';

    /**
     * @param  Collection<int, Satellite>  $satellites
     * @return list<array{id: int, name: string, state: string, version: string|null, protocol: int|null, capabilities: list<string>, roots: list<string>, active_job_ids: list<int>, finished_job_ids: list<int>, registered_at: string|null, last_seen_at: string|null, token_last_used_at: string|null, last_job: array{id: int, type: string, status: string, at: string|null}|null, shares: list<string>}>
     */
    public static function many(Collection $satellites, CarbonInterface $now): array
    {
        $ids = $satellites->pluck('id')->all();

        /** @var Collection<int, SatelliteJob> $lastJobs */
        $lastJobs = SatelliteJob::query()
            ->whereIn('id', SatelliteJob::query()->selectRaw('max(id)')->whereIn('satellite_id', $ids)->groupBy('satellite_id'))
            ->get(['id', 'satellite_id', 'type', 'status', 'finished_at', 'created_at'])
            ->keyBy('satellite_id');

        $tokenUse = PersonalAccessToken::query()
            ->where('tokenable_type', (new Satellite)->getMorphClass())
            ->whereIn('tokenable_id', $ids)
            ->get(['tokenable_id', 'last_used_at'])
            ->groupBy('tokenable_id')
            ->map(fn (Collection $tokens) => $tokens->max('last_used_at'));

        $shares = MediaShare::query()
            ->where('site_type', SiteType::Satellite->value)
            ->whereIn('satellite_id', $ids)
            ->orderByRaw('lower(name)')
            ->get(['satellite_id', 'name'])
            ->groupBy('satellite_id')
            ->map(fn (Collection $rows): array => array_values($rows->pluck('name')->map(fn (mixed $name): string => (string) $name)->all()));

        return array_values($satellites->map(function (Satellite $satellite) use ($now, $lastJobs, $tokenUse, $shares): array {
            $job = $lastJobs->get($satellite->id);
            $used = $tokenUse->get($satellite->id);

            return [
                'id' => $satellite->id,
                'name' => $satellite->name,
                'state' => self::stateOf($satellite, $now),
                'version' => $satellite->version,
                'protocol' => $satellite->protocol,
                'capabilities' => $satellite->capabilities,
                'roots' => $satellite->roots,
                'active_job_ids' => $satellite->active_job_ids,
                'finished_job_ids' => $satellite->finished_job_ids,
                'registered_at' => $satellite->created_at?->toIso8601String(),
                'last_seen_at' => $satellite->last_seen_at?->toIso8601String(),
                'token_last_used_at' => $used instanceof CarbonInterface ? $used->toIso8601String() : null,
                'last_job' => $job === null ? null : [
                    'id' => $job->id,
                    'type' => $job->type->value,
                    'status' => $job->status->value,
                    'at' => ($job->finished_at ?? $job->created_at)?->toIso8601String(),
                ],
                'shares' => $shares->get($satellite->id, []),
            ];
        })->all());
    }

    /** The state of one satellite as the page names it (`waiting` before the first heartbeat). */
    public static function stateOf(Satellite $satellite, CarbonInterface $now): string
    {
        $state = SatelliteStatus::for($satellite, $now);

        return $state === SatelliteStatus::OFFLINE && $satellite->last_seen_at === null ? self::WAITING : $state;
    }

    /**
     * @return array{id: int, name: string, state: string, version: string|null, protocol: int|null, capabilities: list<string>, roots: list<string>, active_job_ids: list<int>, finished_job_ids: list<int>, registered_at: string|null, last_seen_at: string|null, token_last_used_at: string|null, last_job: array{id: int, type: string, status: string, at: string|null}|null, shares: list<string>}
     */
    public static function one(Satellite $satellite, CarbonInterface $now): array
    {
        return self::many(new Collection([$satellite]), $now)[0];
    }
}
