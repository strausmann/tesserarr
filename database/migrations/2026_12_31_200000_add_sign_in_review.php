<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.sign_in_review: the ways in a recovery left in place, until the
 * account has looked at them (ADR-0037). identities.last_used_at: when the
 * linked sign-in last let somebody in. users.password_changed_at: since when the
 * password is the one it is, without keeping anything of the password itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A restore may have added a column to the copy of an older backup before the migrations run.
        if (! Schema::hasColumn('users', 'sign_in_review')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->json('sign_in_review')->nullable();
            });
        }
        if (! Schema::hasColumn('users', 'password_changed_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('password_changed_at')->nullable();
            });
        }
        if (! Schema::hasColumn('identities', 'last_used_at')) {
            Schema::table('identities', function (Blueprint $table): void {
                $table->timestamp('last_used_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['sign_in_review', 'password_changed_at']);
        });
        Schema::table('identities', function (Blueprint $table): void {
            $table->dropColumn('last_used_at');
        });
    }
};
