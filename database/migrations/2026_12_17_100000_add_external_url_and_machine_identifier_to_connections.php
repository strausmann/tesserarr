<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The links into the services (task 22c).
 *
 * - `external_url`: where a person opens the service in the browser (ExternalAddress). Tesserarr never asks it. The
 *   column holds what the operator typed in cleaned form, at most 2048 characters (CHECK).
 * - `machine_identifier`: the identifier of a Plex server, read from the authenticated test and written by
 *   ConnectionTester::keep(), never from a request. It is what the links of a friend into app.plex.tv are built
 *   from. 40 hexadecimal characters (CHECK), null while none was read.
 *
 * Both are hidden attributes of the model: no serialised form of a connection carries them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->text('external_url')->nullable();
            $table->string('machine_identifier', 64)->nullable();
        });

        DB::statement('alter table connections add constraint connections_external_url_length check (external_url is null or char_length(external_url) <= 2048)');
        DB::statement("alter table connections add constraint connections_machine_identifier_format check (machine_identifier is null or machine_identifier ~ '^[0-9a-fA-F]{40}$')");
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
