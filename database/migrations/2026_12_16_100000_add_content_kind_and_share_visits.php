<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The friend's view of the shares (task 21a, Spec 16.17).
 *
 * - `media_shares.content_kind` says what a share holds, for the label of its
 *   row: movies, series, music or other. The operator sets it; `other` is
 *   what a share has until then. The CHECK keeps it to those four.
 * - `share_visits` keeps, per account and share, when the account last opened
 *   the list of shares. "New since your last visit" counts the folders first
 *   seen after that time. A row goes with the account or the share.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_shares', function (Blueprint $table) {
            $table->string('content_kind', 16)->default('other');
        });
        DB::statement("alter table media_shares add constraint media_shares_content_kind check (content_kind in ('movies', 'series', 'music', 'other'))");

        Schema::create('share_visits', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('media_share_id')->constrained('media_shares')->cascadeOnDelete();
            $table->timestampTz('last_visited_at', 6);

            $table->primary(['user_id', 'media_share_id']);
        });
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
