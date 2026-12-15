<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use App\Connections\Plex\PlexWebLink;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * A connection to one Sonarr, Radarr, Prowlarr, Syncthing or Plex (task 19).
 * Any number per kind; the `slug` names it from outside.
 *
 * The key is stored encrypted (the cast) and is a hidden attribute: it is in
 * no array or JSON form of the model, so a model handed to a view, a log line
 * or a response cannot carry it. The external address and the identifier of a
 * Plex server are hidden the same way (task 22c): a friend never sees them, and
 * one place (ConnectionLinks) decides who gets a link built from them.
 * `machine_identifier` is not fillable: only a test writes it. Pages and answers list the fields they show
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
 * @property string|null $external_url where a person opens the service (ExternalAddress); never asked, hidden
 * @property string|null $machine_identifier the identifier of a Plex server, read by a test and never typed; hidden
 */
#[Fillable(['kind', 'slug', 'name', 'base_url', 'api_key', 'api_key_set_at', 'via_satellite_id', 'last_status', 'last_checked_at', 'external_url'])]
#[Hidden(['api_key', 'external_url', 'machine_identifier'])]
final class Connection extends Model
{
    protected $table = 'connections';

    /** The last probe, or null when the connection was never tested. */
    public function lastState(): ?string
    {
        $state = $this->last_status['state'] ?? null;

        return is_string($state) ? $state : null;
    }

    /**
     * The link into one library of this Plex server at app.plex.tv, built from the identifier the last
     * authenticated test read and never from the address of the server (task 22c). Null while no valid identifier is
     * stored or when the key of the library could not be part of a link.
     */
    public function plexLibraryLink(string $sectionKey): ?string
    {
        $identifier = $this->machine_identifier;
        if ($this->kind !== ConnectionKind::Plex || ! ProbeResult::isMachineIdentifier($identifier)) {
            return null;
        }
        try {
            return PlexWebLink::library((string) $identifier, $sectionKey);
        } catch (InvalidArgumentException) {
            return null;
        }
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
