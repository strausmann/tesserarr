<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the operator decided about the setup checklist (task 22a): the optional
 * steps skipped, whether the card on the start page was hidden, and when the
 * checklist was first seen complete. One row, id 1.
 *
 * A step is never "done" because of this table: done is derived from the real
 * state (App\Setup\SetupChecklist). `completed_at` is a note for the operator,
 * nothing reads it to decide anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setup_state', function (Blueprint $table) {
            $table->smallInteger('id')->primary();
            $table->jsonb('skipped_steps')->default('[]');
            $table->timestampTz('dismissed_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
        });
        DB::statement('alter table setup_state add constraint setup_state_single_row check (id = 1)');
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
