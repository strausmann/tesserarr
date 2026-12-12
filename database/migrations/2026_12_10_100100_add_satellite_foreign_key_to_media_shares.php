<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The foreign key the media shares table left open until the satellites exist
 * (task 17, carry-over K30): `media_shares.satellite_id` names a satellite, and
 * the column gets its index.
 *
 * ON DELETE RESTRICT, on purpose. A satellite is revoked (`revoked_at`), never
 * deleted, and its shares stay entered after a revocation. Were a row deleted
 * all the same (by hand, by a future clean-up), CASCADE would take the shares
 * and with them the grants on them, and SET NULL would break the share's own
 * CHECK (a satellite share needs its satellite): both silently. RESTRICT makes
 * the deletion fail until somebody has dealt with the shares.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table media_shares add constraint media_shares_satellite_id_foreign foreign key (satellite_id) references satellites (id) on delete restrict');
        DB::statement('create index media_shares_satellite_id_index on media_shares (satellite_id)');
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
