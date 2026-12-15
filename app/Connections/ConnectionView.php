<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use App\Models\User;
use App\Satellites\Satellite;

/**
 * What the pages and answers show of a connection (task 19): the fields
 * listed here and nothing else. Never the key (only whether there is one), and
 * the address only on the detail page of somebody who may see connections.
 *
 * `row()` carries no link into the service (task 22c): the status page, the setup assistant and the test
 * endpoint share it, and not all of them are for somebody who may see connections. The pages that may show
 * a link set `open_url` themselves, through ConnectionLinks.
 */
final class ConnectionView
{
    /**
     * A row of a list: the overview, the status page.
     *
     * @return array{slug: string, name: string, kind: string, state: string, version: string|null, latency_ms: int|null, error_class: string|null, reauth_required: bool, checked_at: string|null, via_satellite: string|null}
     */
    public static function row(Connection $connection, ?string $satelliteName = null): array
    {
        return [
            'slug' => $connection->slug,
            'name' => $connection->name,
            'kind' => $connection->kind->value,
            'state' => $connection->lastState() ?? 'unchecked',
            'version' => is_string($connection->last_status['version'] ?? null) ? $connection->last_status['version'] : null,
            'latency_ms' => is_int($connection->last_status['latency_ms'] ?? null) ? $connection->last_status['latency_ms'] : null,
            'error_class' => is_string($connection->last_status['error_class'] ?? null) ? $connection->last_status['error_class'] : null,
            'reauth_required' => $connection->reauthRequired(),
            'checked_at' => $connection->last_checked_at?->toIso8601String(),
            'via_satellite' => $satelliteName,
        ];
    }

    /**
     * The overview: the groups in the order of the cards, one per kind, empty ones too.
     *
     * @return list<array<string, mixed>>
     */
    public static function groups(User $viewer): array
    {
        $satellites = Satellite::query()->pluck('name', 'id');
        $all = Connection::query()->orderByRaw('lower(name)')->get();

        return array_map(
            static fn (ConnectionKind $kind): array => [
                'kind' => $kind->value,
                'items' => $all->filter(fn (Connection $c) => $c->kind === $kind)
                    ->map(fn (Connection $c) => self::row($c, $c->via_satellite_id === null ? null : ($satellites[$c->via_satellite_id] ?? null)) + ['open_url' => ConnectionLinks::forViewer($viewer, $c)])
                    ->values()->all(),
            ],
            ConnectionKind::cases(),
        );
    }

    /**
     * The detail page.
     *
     * @return array<string, mixed>
     */
    public static function detail(Connection $connection, User $viewer): array
    {
        $satellite = $connection->via_satellite_id === null ? null : Satellite::query()->whereKey($connection->via_satellite_id)->value('name');

        return self::row($connection, is_string($satellite) ? $satellite : null) + [
            'base_url' => $connection->base_url,
            'has_key' => $connection->getRawOriginal('api_key') !== null,
            'key_set_at' => $connection->api_key_set_at?->toIso8601String(),
            'via_satellite_id' => $connection->via_satellite_id,
            // The external address as typed (for the field) and the link "Open" (the same address, or Plex Web for a Plex without one).
            'external_url' => ConnectionLinks::storedFor($viewer, $connection),
            'open_url' => ConnectionLinks::forViewer($viewer, $connection),
        ];
    }
}
