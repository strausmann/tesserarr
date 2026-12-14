<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The connections to Sonarr, Radarr, Prowlarr, Syncthing and Plex (task 19).
 *
 * - Any number of connections of each kind: nothing is unique on `kind` alone,
 *   and there is no default instance. The `slug` names a connection to the
 *   outside (address, command line); it is unique over all kinds and made of
 *   lowercase letters, digits and single hyphens. The name is unique within its
 *   kind, without regard to case.
 * - `api_key` holds the key of the service, encrypted by the model's cast (the
 *   column is text, the stored value is a ciphertext). Null for a Plex that
 *   still waits for the sign-in and for a Syncthing that a satellite reaches
 *   with its own key. `api_key_set_at` says when it was last written.
 * - `via_satellite_id`: only Syncthing may be reached through a satellite
 *   (CHECK). The foreign key restricts, like the one of the media shares: a
 *   satellite is revoked, not deleted.
 * - `last_status` is the last probe as the four fields of a ProbeResult plus
 *   `reauth_required`; `last_checked_at` is when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connections', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->string('slug', 60)->unique();
            $table->string('name', 80);
            $table->string('base_url', 2048);
            $table->text('api_key')->nullable();
            $table->timestamp('api_key_set_at')->nullable();
            $table->foreignId('via_satellite_id')->nullable()->constrained('satellites')->restrictOnDelete();
            $table->jsonb('last_status')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        DB::statement('create unique index connections_kind_name_lower_unique on connections (kind, lower(name))');
        DB::statement("alter table connections add constraint connections_kind check (kind in ('sonarr', 'radarr', 'prowlarr', 'syncthing', 'plex'))");
        DB::statement("alter table connections add constraint connections_slug_format check (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$')");
        DB::statement("alter table connections add constraint connections_satellite_only_syncthing check (via_satellite_id is null or kind = 'syncthing')");
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
