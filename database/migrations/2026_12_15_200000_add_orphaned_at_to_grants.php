<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orphaned grant rules (task 21, security review L4). A rule names a folder by
 * its path; when the index loses that folder (removed, or the mount was gone
 * during a scan) the rule stays, but a new folder of the same name must not
 * inherit it. `orphaned_at` marks such a rule: the GrantGate ignores it, the
 * rules page shows it, and an operator reactivates it (the folder is known to
 * the index again) or deletes it. The rule is never deleted by a scan, so a
 * short disappearance loses nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grants', function (Blueprint $table) {
            $table->timestampTz('orphaned_at')->nullable();
        });
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
