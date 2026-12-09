<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link intents (task 16, Spec 9.2): the one-time mark that an account holder
 * who confirmed with a fresh second factor may bind one more sign-in method to
 * the account. Bound to the account, the session, the target method and, for
 * OIDC, the provider; valid for five minutes and used once.
 *
 * - token_hash is the SHA-256 of the mark; the mark itself lives in the
 *   session of the browser that asked for it, never in the database.
 * - session_id_hash is the SHA-256 of the session id: a mark stolen from
 *   one session is no use in another.
 * - target_provider_id names the OIDC provider the callback must come from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('link_intents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('session_id_hash', 64);
            $table->string('target_method', 32);
            $table->foreignId('target_provider_id')->nullable()->constrained('oidc_providers')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
        });
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
