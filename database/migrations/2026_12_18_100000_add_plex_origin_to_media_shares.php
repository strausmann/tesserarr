<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a media share came from (task 22b): the Plex library it was made from.
 *
 * - `plex_connection_id` and `plex_section_key` are set by the import from Plex and by
 *   nothing else. The foreign key sets the connection to null when the connection is
 *   deleted: the share stays.
 * - The CHECK is one-sided on purpose: a connection needs a key, a key may stay without
 *   its connection. A two-sided CHECK would make deleting a connection fail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_shares', function (Blueprint $table) {
            $table->foreignId('plex_connection_id')->nullable()->constrained('connections')->nullOnDelete();
            $table->string('plex_section_key', 20)->nullable();
        });
        DB::statement('alter table media_shares add constraint media_shares_plex_origin check (plex_connection_id is null or plex_section_key is not null)');
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
