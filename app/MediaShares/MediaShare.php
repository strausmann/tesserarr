<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

use App\Connections\Connection;
use App\Connections\Plex\PlexWebLink;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A media share (task 17, Spec 16.1): one root folder at one place of
 * execution. Grants (task 20) name a share and a path below its root; the
 * path is resolved and checked by PathResolver where the files are.
 *
 * - `central`: the files are on this server; `root_path` is an absolute path
 *   (AbsolutePath), `satellite_id` and `root_name` are empty.
 * - `satellite`: the files are behind a satellite; only the name of its root
 *   (`root_name`) and the satellite are kept here, the path is the satellite's
 *   own (task 18). `root_path` is empty.
 *
 * The shape is checked before every write (saving) and again by the CHECK of
 * the table. `path_mappings` are validated on assignment (PathMappings) and
 * never leave the model in an array or JSON form ($hidden): nothing in 0.1.0
 * shows them.
 *
 * @property int $id
 * @property string $name
 * @property SiteType $site_type
 * @property int|null $satellite_id
 * @property string|null $root_name
 * @property string|null $root_path
 * @property list<array{from: string, to: string}>|null $path_mappings
 * @property ContentKind $content_kind movies, series, music or other (task 21a): what the share holds, for the friend's list
 * @property string $index_status never, scanning, ready or failed (task 18a)
 * @property Carbon|null $indexed_at the end of the last scan of the whole share
 * @property Carbon|null $index_started_at when the scan that holds the status began
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'site_type', 'satellite_id', 'root_name', 'root_path', 'path_mappings', 'content_kind'])]
#[Hidden(['path_mappings'])]
final class MediaShare extends Model
{
    protected $table = 'media_shares';

    protected static function booted(): void
    {
        self::saving(function (self $share): void {
            $share->assertShape();
        });
    }

    /**
     * The Plex connection this share was made from (task 22b: `plex_connection_id`, set by the import and by nothing
     * else). Empty for a share made by hand, and for every share while 22b's columns are not there.
     *
     * @return BelongsTo<Connection, $this>
     */
    public function plexConnection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'plex_connection_id');
    }

    /**
     * The link "Open in Plex" of a share that was made from a Plex library: the whole library at app.plex.tv, built
     * from the identifier of the server and the key of the library (task 22c). Null for a share made by hand, for a
     * share whose connection is gone, and while the server's identifier has not been read by a test. The caller
     * loads `plexConnection` for a list of shares, so no share asks the database on its own.
     */
    public function plexWebUrl(): ?string
    {
        $key = $this->getAttribute('plex_section_key');
        if (! is_string($key) || $key === '') {
            return null;
        }
        $connection = $this->plexConnection;

        return $connection?->plexLibraryLink($key);
    }

    /**
     * What the friend's list opens (task 22c): the library link, and for a share made from a library whose server
     * identifier no test has read yet, the opening page of Plex Web (the button then says "Open Plex", not "Open in
     * Plex"). Null for a share made by hand. An identifier that is stored but unusable is no case for the opening
     * page: that is a defect to see, not one to cover.
     */
    public function plexOpenUrl(): ?string
    {
        $key = $this->getAttribute('plex_section_key');
        $connection = $this->plexConnection;
        if (! is_string($key) || $key === '' || $connection === null) {
            return null;
        }

        return $connection->machine_identifier === null ? PlexWebLink::home() : $this->plexWebUrl();
    }

    /** @throws InvalidMediaShare */
    private function assertShape(): void
    {
        $path = $this->getAttribute('root_path');
        $name = $this->getAttribute('root_name');
        $satellite = $this->getAttribute('satellite_id');

        if ($this->site_type === SiteType::Central) {
            if ($satellite !== null || $name !== null) {
                throw new InvalidMediaShare('A central share has neither a satellite nor a root name.');
            }
            $this->attributes['root_path'] = AbsolutePath::clean($path);

            return;
        }

        if ($path !== null || $satellite === null || ! is_string($name) || $name === '') {
            throw new InvalidMediaShare('A satellite share has a satellite and a root name, and no path.');
        }
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'site_type' => SiteType::class,
            'content_kind' => ContentKind::class,
            'satellite_id' => 'integer',
            'indexed_at' => 'datetime',
            'index_started_at' => 'datetime',
        ];
    }

    /** @return Attribute<list<array{from: string, to: string}>|null, mixed> */
    protected function pathMappings(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value === null ? null : json_decode($value, true, 8, JSON_THROW_ON_ERROR),
            set: function (mixed $value): ?string {
                $clean = PathMappings::normalise($value);

                return $clean === null ? null : json_encode($clean, JSON_THROW_ON_ERROR);
            },
        );
    }
}
