<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Recovery codes of our own (task 12, Spec 9.3): ten per set, shown once,
| stored as a keyed hash only (App\Mfa\RecoveryCodes), each usable once.
| `factor` and `factor_ref` name the second factor the set was made with.
|
| Fortify's own codes (users.two_factor_recovery_codes, eight, encrypted,
| readable at any time) are no longer used: the column is emptied here and
| nothing writes it again (App\Mfa\EnableTwoFactorWithoutFortifyCodes). The
| column itself stays until the next minor (expand, then contract).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recovery_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('factor', 16);
            $table->string('factor_ref', 64);
            $table->string('code_hash', 64);
            $table->timestampTz('used_at')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'code_hash']);
        });
        DB::statement("alter table recovery_codes add constraint recovery_codes_factor check (factor in ('totp', 'passkey'))");

        DB::table('users')->whereNotNull('two_factor_recovery_codes')->update(['two_factor_recovery_codes' => null]);
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
