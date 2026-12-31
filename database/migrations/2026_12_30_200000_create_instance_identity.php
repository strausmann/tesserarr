<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Database\InstanceIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Which installation this database belongs to (ADR-0034): a random number made
 * once. tesserarr:restore compares it to tell a backup of another installation
 * from one of this one. It travels with every backup and nothing deletes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        InstanceIdentity::ensure(DB::connection());
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
