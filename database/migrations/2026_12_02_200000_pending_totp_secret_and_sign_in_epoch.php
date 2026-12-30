<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Task 12, review round 1:
|
| - `two_factor_pending_secret`: setting the authenticator app up anew keeps
|   the confirmed app until the first code of the new one is confirmed; the
|   new secret waits here (I1). Encrypted like `two_factor_secret`.
| - `sign_in_epoch`: a number every session of the account remembers at
|   sign-in; raising it signs the account out everywhere, whatever the
|   session driver (operator reset, M5).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_pending_secret')->nullable();
        });
        // A restore of an older backup adds this column itself (ADR-0034).
        if (! Schema::hasColumn('users', 'sign_in_epoch')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('sign_in_epoch')->default(0);
            });
        }
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
