<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Status;

use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionLinks;
use App\Connections\ConnectionView;
use App\MediaShares\MediaShare;
use App\MediaShares\SiteType;
use App\Models\User;
use App\Satellites\Satellite;
use App\Satellites\SatelliteView;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What the start page and the status page show of the instance's health: the satellites and the connections.
 * One class for both pages, so there is one computation: the state of a satellite is the one `SatelliteView` names
 * (from the heartbeat and the clock), the rows of the connections are those of `ConnectionView`.
 *
 * Only the fields the pages list, never a model: no token, no address, no key, no job. A page that may see this
 * needs `status.view`; the callers check that, this class decides nothing about rights. The number of queries is
 * fixed (three: satellites, their shares, connections), however many rows there are.
 */
final class StatusOverview
{
    /**
     * The names of the media shares of a satellite are a matter of `shares.manage`, not of `status.view`: they are in
     * the rows only when `$withShares` says the viewer may see them, and not at all otherwise (no key, no count).
     *
     * @return array{satellites: list<array<string, mixed>>, connections: list<array<string, mixed>>}
     */
    public static function health(CarbonInterface $now, ?User $linksFor = null, bool $withShares = false): array
    {
        $satellites = Satellite::query()->orderByRaw('lower(name)')->get(['id', 'name', 'version', 'last_seen_at', 'revoked_at']);

        return [
            'satellites' => self::satellites($satellites, $now, $withShares),
            'connections' => self::connections($satellites->pluck('name', 'id'), $linksFor),
        ];
    }

    /**
     * The satellites that are not revoked, by name.
     *
     * @param  Collection<int, Satellite>  $satellites
     * @return list<array<string, mixed>>
     */
    private static function satellites(Collection $satellites, CarbonInterface $now, bool $withShares): array
    {
        $active = $satellites->whereNull('revoked_at');

        $shares = ! $withShares ? collect() : MediaShare::query()
            ->where('site_type', SiteType::Satellite->value)
            ->whereIn('satellite_id', $active->pluck('id')->all())
            ->orderByRaw('lower(name)')
            ->get(['satellite_id', 'name'])
            ->groupBy('satellite_id')
            ->map(fn (Collection $rows): array => array_values($rows->pluck('name')->map(fn (mixed $name): string => (string) $name)->all()));

        return array_values($active->map(fn (Satellite $satellite): array => [
            'id' => (int) $satellite->id,
            'name' => $satellite->name,
            'state' => SatelliteView::stateOf($satellite, $now),
            'version' => $satellite->version,
            'last_seen_at' => $satellite->last_seen_at?->toIso8601String(),
        ] + ($withShares ? ['shares' => $shares->get($satellite->id, [])] : []))->all());
    }

    /**
     * One row per connection, by kind (the order of the cards) and then by name. The link "Open" is added for a viewer
     * who may see connections (`$linksFor`); without one a row carries none.
     *
     * @param  Collection<int, string>  $satelliteNames  by id
     * @return list<array<string, mixed>>
     */
    public static function connections(Collection $satelliteNames, ?User $linksFor = null): array
    {
        $order = array_flip(ConnectionKind::values());
        // Asked once, not for every row: a question per row is a query per row.
        $mayOpen = $linksFor !== null && ConnectionLinks::canOpen($linksFor);

        return array_values(Connection::query()->get()
            ->sortBy([
                fn (Connection $a, Connection $b) => $order[$a->kind->value] <=> $order[$b->kind->value],
                fn (Connection $a, Connection $b) => strcasecmp($a->name, $b->name),
            ])
            ->map(fn (Connection $c): array => ConnectionView::row($c, $c->via_satellite_id === null ? null : ($satelliteNames[$c->via_satellite_id] ?? null))
                + ($linksFor === null ? [] : ['open_url' => $mayOpen ? ConnectionLinks::openUrl($c) : null]))
            ->all());
    }
}
