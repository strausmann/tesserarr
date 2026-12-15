<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Catalog\FolderSortKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Grants (task 21, Spec 16.17): a rule names a media share, an account or
 * everybody (`user_id` NULL, the default grant) and a folder below the root of
 * the share (`relative_path`, '' is the whole share). What the account may see
 * is every folder inside such a path and the folders on the way to it.
 *
 * - A rule is unique per share, account and path; NULL counts as one value
 *   (NULLS NOT DISTINCT), so there is one default grant per path.
 * - A share with grants cannot be deleted: the foreign key restricts it, and
 *   the page says why (issue 224). Deleting an account removes its rules.
 * - `folder_index.sort_key` is the key a level is sorted and indexed by: the
 *   name without a leading article, lower case, umlauts and accents folded
 *   (App\Catalog\FolderSortKey). The index serves one page of a level in that
 *   order and the jump to a letter; it is filled for the rows that exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('media_share_id')->constrained('media_shares')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->text('relative_path');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['media_share_id', 'user_id'], 'grants_share_user_index');
        });
        DB::statement('create unique index grants_share_user_path_unique on grants (media_share_id, user_id, relative_path) nulls not distinct');

        Schema::table('folder_index', function (Blueprint $table) {
            $table->text('sort_key')->default('');
        });

        $keys = new FolderSortKey;
        DB::table('folder_index')->select('media_share_id', 'path', 'name')->orderBy('media_share_id')->orderBy('path')
            ->chunk(1000, function ($rows) use ($keys): void {
                foreach ($rows as $row) {
                    DB::table('folder_index')
                        ->where('media_share_id', $row->media_share_id)
                        ->where('path', $row->path)
                        ->update(['sort_key' => $keys->of((string) $row->name)]);
                }
            });

        // C collation: the order of the keys is the order of their bytes, on every server.
        DB::statement('create index folder_index_level_order on folder_index (media_share_id, parent_path, (sort_key collate "C"), name)');
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
