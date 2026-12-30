<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\RecipientKey;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The fingerprint of a PGP key leads to the key on a key server and there to a name and an address, so it is
 * not kept in the clear beside the encrypted key: the column goes, with what it held. What a page shows of a
 * key (App\Mail\KeyFacts) is stored encrypted instead, so that no page has to check the key again; it is
 * worked out here for the keys that are stored already.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('pgp_fingerprint');
            $table->text('pgp_key_facts')->nullable();
        });

        User::query()->whereNotNull('pgp_public_key')->eachById(function (User $user): void {
            $facts = RecipientKey::factsOf((string) $user->pgp_public_key);
            $user->timestamps = false;
            $user->forceFill(['pgp_key_facts' => $facts === null ? null : json_encode($facts->toArray())])->saveQuietly();
        });
    }

    public function down(): void
    {
        // Forward only.
    }
};
