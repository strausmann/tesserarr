<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A connection to one Sonarr, Radarr, Prowlarr, Syncthing or Plex (task 19).
 * Any number per kind; the `slug` names it from outside.
 *
 * The key is stored encrypted (the cast) and is a hidden attribute: it is in
 * no array or JSON form of the model, so a model handed to a view, a log line
 * or a response cannot carry it. Pages and answers list the fields they show
 * (ConnectionView), never the model.
 *
 * @property int $id
 * @property ConnectionKind $kind
 * @property string $slug
 * @property string $name
 * @property string $base_url
 * @property string|null $api_key
 * @property Carbon|null $api_key_set_at
 * @property int|null $via_satellite_id
 * @property array<string, mixed>|null $last_status
 * @property Carbon|null $last_checked_at
 */
#[Fillable(['kind', 'slug', 'name', 'base_url', 'api_key', 'api_key_set_at', 'via_satellite_id', 'last_status', 'last_checked_at'])]
#[Hidden(['api_key'])]
final class Connection extends Model
{
    protected $table = 'connections';

    /** The last probe, or null when the connection was never tested. */
    public function lastState(): ?string
    {
        $state = $this->last_status['state'] ?? null;

        return is_string($state) ? $state : null;
    }

    /** A Plex whose last answer was 401: the token is not valid any more and the sign-in is due again. */
    public function reauthRequired(): bool
    {
        return $this->kind === ConnectionKind::Plex && ($this->last_status['reauth_required'] ?? false) === true;
    }

    protected function casts(): array
    {
        return [
            'kind' => ConnectionKind::class,
            'api_key' => 'encrypted',
            'api_key_set_at' => 'datetime',
            'last_status' => 'array',
            'last_checked_at' => 'datetime',
        ];
    }
}
