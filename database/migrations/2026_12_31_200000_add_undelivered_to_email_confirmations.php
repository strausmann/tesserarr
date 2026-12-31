<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** email_confirmations.undelivered: why the mail with this link did not go out, as a reason word; null otherwise. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_confirmations', function (Blueprint $table): void {
            $table->string('undelivered', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('email_confirmations', function (Blueprint $table): void {
            $table->dropColumn('undelivered');
        });
    }
};
