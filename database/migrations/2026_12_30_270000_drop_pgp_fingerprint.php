<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The fingerprint of a PGP key leads to the key on a key server and there to a name and an address, so it is
 * not kept in the clear beside the encrypted key: the column goes, with what it held, and the fingerprint is
 * read from the decrypted key where it is shown (App\Mail\RecipientKey::fingerprintOf).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('pgp_fingerprint');
        });
    }

    public function down(): void
    {
        // Forward only.
    }
};
