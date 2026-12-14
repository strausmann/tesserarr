<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The folder index of a media share (task 18a, N11): one row per folder, never
 * a file. It is the base of the search and of the level browser (task 21).
 *
 * - `path` is relative to the share root, '' is the root (whose `parent_path`
 *   is NULL). `entry_count` counts the direct entries (files, folders, links),
 *   `child_folder_count` the folders among them, `size_bytes` the sizes of all
 *   regular files below, recursively. `first_seen_at` is set once; `scanned_at`
 *   is the start of the scan that last reported the folder, which is also how
 *   the end of a scan finds the folders that disappeared.
 * - The unique index is the target of the upsert. The index on (share, parent,
 *   name) serves one page of a folder's children; the trigram index on `name`
 *   serves a search by a fragment of at least three characters (pg_trgm).
 *   pg_trgm is a trusted extension: the owner of the database may create it.
 * - Deleting a share deletes its index.
 *
 * `media_shares.index_status` is never | scanning | ready | failed; the CHECK
 * keeps it to those. `index_started_at` marks a running scan so that two scans
 * of one share cannot run at once (a scan that died is taken over after two
 * hours). `indexed_at` is the end of the last complete scan of the whole share.
 *
 * `satellite_index_batches` makes a batch from a satellite idempotent: the
 * pair (job, batch number) is taken once. `final` marks the last batch; the
 * first `received_at` of a job is the start of its scan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create extension if not exists pg_trgm');

        Schema::create('folder_index', function (Blueprint $table) {
            $table->foreignId('media_share_id')->constrained('media_shares')->cascadeOnDelete();
            $table->text('path');
            $table->text('parent_path')->nullable();
            $table->text('name');
            $table->integer('depth');
            $table->integer('entry_count');
            $table->integer('child_folder_count');
            $table->bigInteger('size_bytes');
            $table->timestampTz('mtime', 0);
            $table->timestampTz('first_seen_at', 6);
            $table->timestampTz('scanned_at', 6);

            $table->unique(['media_share_id', 'path'], 'folder_index_share_path_unique');
            $table->index(['media_share_id', 'parent_path', 'name'], 'folder_index_children_index');
        });

        DB::statement('create index folder_index_name_trgm on folder_index using gin (name gin_trgm_ops)');

        Schema::table('media_shares', function (Blueprint $table) {
            $table->string('index_status', 16)->default('never');
            $table->timestampTz('index_started_at', 6)->nullable();
            $table->timestampTz('indexed_at', 6)->nullable();
        });
        DB::statement("alter table media_shares add constraint media_shares_index_status check (index_status in ('never', 'scanning', 'ready', 'failed'))");

        Schema::create('satellite_index_batches', function (Blueprint $table) {
            $table->foreignId('satellite_job_id')->constrained('satellite_jobs')->cascadeOnDelete();
            $table->unsignedInteger('batch_no');
            $table->boolean('final')->default(false);
            $table->timestampTz('received_at', 6);

            $table->primary(['satellite_job_id', 'batch_no']);
        });
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
