<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The fingerprint of a PGP key leads to the key on a key server and there to a name and an address, so it is
 * not kept in the clear beside the encrypted key: the column goes, with what it held. What a page shows of a
 * key (App\Mail\KeyFacts) is stored encrypted instead. The migration changes the schema only and reads no key:
 * for the keys that are stored already the scheduler works it out afterwards (App\Mail\UncheckedKeys), so that
 * no upgrade waits on key checks under a table lock or stops at a key that cannot be read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('pgp_fingerprint');
            $table->text('pgp_key_facts')->nullable();
        });
    }

    public function down(): void
    {
        // Forward only.
    }
};
