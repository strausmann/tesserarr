<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Satellites and their jobs (task 18, Spec 16.2): a satellite runs next to a
 * media share, registers with a token of its own and fetches its jobs.
 *
 * - `satellites`: the satellite, its last heartbeat (`last_seen_at`, `version`,
 *   `protocol`, `capabilities`, `roots` as the satellite reported them) and
 *   the job ids it named in that heartbeat (`active_job_ids`,
 *   `finished_job_ids`, only shown in 0.1.0). A satellite is revoked, never
 *   deleted: `revoked_at` ends its token, the row stays for the shares and
 *   jobs that name it. The name is unique without regard to case.
 * - `satellite_jobs`: one narrow, already decided job for one satellite.
 *   `status` is queued, claimed, done, failed or expired; the CHECK keeps the
 *   column to those, whatever code writes it. The job id is the idempotency
 *   key of a result. The foreign key restricts: a satellite with jobs cannot
 *   be removed from under them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satellites', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('version', 40)->nullable();
            $table->unsignedSmallInteger('protocol')->nullable();
            $table->jsonb('capabilities')->default('[]');
            $table->jsonb('roots')->default('[]');
            $table->jsonb('active_job_ids')->default('[]');
            $table->jsonb('finished_job_ids')->default('[]');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        DB::statement('create unique index satellites_name_lower_unique on satellites (lower(name))');

        Schema::create('satellite_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('satellite_id')->constrained('satellites')->restrictOnDelete();
            $table->string('type', 32);
            $table->jsonb('payload')->default('{}');
            $table->string('status', 16)->default('queued');
            $table->jsonb('result')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['satellite_id', 'status', 'id'], 'satellite_jobs_claim_index');
        });

        DB::statement("alter table satellite_jobs add constraint satellite_jobs_status check (status in ('queued', 'claimed', 'done', 'failed', 'expired'))");
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
