<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| The first run (task 11, Spec 9.1): the one-time setup code is an
| invitation of kind `setup`; redeeming it makes the first operator. Like an
| access invitation it names no account.
*/
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table invitations drop constraint invitations_kind');
        DB::statement("alter table invitations add constraint invitations_kind check (kind in ('access', 'recovery', 'setup'))");
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
