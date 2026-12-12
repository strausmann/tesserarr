<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Media shares (task 17, Spec 16.1): one configured root path at one place of
 * execution, either the central instance (`central`: the path is on this
 * server) or a satellite (`satellite`: only the root's name is kept here, the
 * path is the satellite's own business, task 18).
 *
 * - `satellite_id` has no foreign key yet: the satellites table arrives with
 *   task 18, which adds the constraint (and the column's index) in its own
 *   migration. Until then no satellite share is made through the interface.
 * - `root_name` is the name the satellite gives the root; `root_path` exists
 *   only for `central`. The CHECK below holds that in the database, whatever
 *   code writes the row.
 * - `path_mappings` (jsonb): prefix mappings to the view of Plex and the Arr
 *   services. In the data model since 0.1.0, validated by the model, not
 *   shown anywhere before 0.2.0 (Spec 16.17 e).
 * - A name is unique without regard to case, like a role's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_shares', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('site_type', 16);
            $table->unsignedBigInteger('satellite_id')->nullable();
            $table->string('root_name', 120)->nullable();
            $table->string('root_path', 4096)->nullable();
            $table->jsonb('path_mappings')->nullable();
            $table->timestamps();
        });

        DB::statement('create unique index media_shares_name_lower_unique on media_shares (lower(name))');
        DB::statement(<<<'SQL'
            alter table media_shares add constraint media_shares_site_shape check (
                (site_type = 'central' and root_path is not null and satellite_id is null and root_name is null)
                or (site_type = 'satellite' and root_name is not null and satellite_id is not null and root_path is null)
            )
            SQL);
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
