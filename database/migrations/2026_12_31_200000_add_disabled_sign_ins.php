<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ways to sign in that a recovery switched off (ADR-0037): since when, per
 * password, passkey and linked identity. users.recovery_pending: the new way
 * that still has to prove the second factor before the others are switched
 * off. users.recovery_review_at: a recovery the account has not looked through
 * yet. users.sign_ins_disabled_at: when ways were last switched off, written by
 * that alone and never cleared (a restore asks it). identities.last_used_at: when the linked sign-in last let somebody in.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'users' => ['password_disabled_at' => 'timestamp', 'recovery_pending' => 'json', 'recovery_review_at' => 'timestamp', 'sign_ins_disabled_at' => 'timestamp'],
        'passkeys' => ['disabled_at' => 'timestamp'],
        'identities' => ['disabled_at' => 'timestamp', 'last_used_at' => 'timestamp'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
            // The copy of a backup so old that a table is not there yet (a restore runs this on it).
            if (! Schema::hasTable($name)) {
                continue;
            }
            foreach ($columns as $column => $type) {
                // A restore may have added a column to the copy of an older backup before the migrations run.
                if (! Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->addColumn($type, $column, ['nullable' => true]));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(array_keys($columns)));
        }
    }
};
