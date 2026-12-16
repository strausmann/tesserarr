<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The path pairs of the import from Plex (task 22b): per Plex connection, the folder as the
 * Plex server names it and the folder as Tesserarr sees it. They help only the proposal of the
 * import; they are not the path mappings of a share.
 *
 * - One row per `(connection_id, plex_prefix)`; at most 32 per connection (checked under the lock
 *   `media_shares.root`).
 * - The prefixes are at most 1024 bytes so that the unique index fits a btree page.
 * - `created_by` is set to null when the account goes: the pair stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plex_import_prefixes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained('connections')->cascadeOnDelete();
            $table->string('plex_prefix', 1024);
            $table->string('local_prefix', 1024);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->unique(['connection_id', 'plex_prefix']);
        });
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
