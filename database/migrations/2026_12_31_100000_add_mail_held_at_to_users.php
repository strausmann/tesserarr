<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** users.mail_held_at: no mail goes to the account unencrypted until it stores a PGP key (ADR-0034). */
return new class extends Migration
{
    public function up(): void
    {
        // A restore adds the column to the copy of an older backup before the migrations run.
        if (! Schema::hasColumn('users', 'mail_held_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('mail_held_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('mail_held_at');
        });
    }
};
