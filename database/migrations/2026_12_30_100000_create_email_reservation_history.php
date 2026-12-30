<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When an account first reserved an address (ADR-0030), so that switching
 * between addresses or asking again after a release cannot hold one for
 * longer than 24 hours. The address is its blind index only; a row is pruned
 * two days after the first reservation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_reservation_history', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('bidx');
            $table->timestampTz('first_reserved_at');
            $table->timestampTz('blocked_until')->nullable();
            $table->primary(['user_id', 'bidx']);
        });

        // Addresses reserved before this table: they started a day before they run out.
        DB::statement("insert into email_reservation_history (user_id, bidx, first_reserved_at)
            select user_id, bidx, reserved_until - interval '24 hours' from account_email_claims
            where kind = 'pending' and reserved_until is not null");
    }
};
