<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mail delivery (task 10a).
 *
 * - mail_accounts holds the one sending account the operator sets up in the
 *   interface: SMTP, or JMAP with a token, an app password or an OAuth
 *   sign-in. Every secret and every address is ciphertext of
 *   App\Privacy\PiiEncrypter (`text`), like the personal data of task 8a;
 *   `state` says whether mail can go out. One row (id 1).
 * - users.pgp_fingerprint names the key in users.pgp_public_key (encrypted
 *   since task 8a): the fingerprint is shown, the key holds the address.
 *
 * Forward only (Spec, "Datenbank und Migrationen"): down() is not maintained.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('pgp_fingerprint', 64)->nullable();
        });

        Schema::create('mail_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('transport', 8)->nullable();
            $table->string('state', 24)->default('unconfigured');
            $table->text('from_address')->nullable();
            $table->string('from_name', 100)->nullable();

            $table->string('smtp_host', 255)->nullable();
            $table->unsignedInteger('smtp_port')->nullable();
            $table->string('smtp_encryption', 8)->nullable();
            $table->text('smtp_username')->nullable();
            $table->text('smtp_password')->nullable();

            $table->text('jmap_session_url')->nullable();
            $table->string('jmap_auth', 16)->nullable();
            $table->text('jmap_username')->nullable();
            $table->text('jmap_secret')->nullable();

            $table->text('oauth_issuer')->nullable();
            $table->jsonb('oauth_metadata')->nullable();
            $table->text('oauth_client_id')->nullable();
            $table->text('oauth_access_token')->nullable();
            $table->text('oauth_refresh_token')->nullable();
            $table->timestamp('oauth_expires_at')->nullable();
            $table->text('oauth_pending')->nullable();

            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::statement("alter table mail_accounts add constraint mail_accounts_transport check (transport is null or transport in ('smtp', 'jmap'))");
        DB::statement("alter table mail_accounts add constraint mail_accounts_state check (state in ('unconfigured', 'ready', 'signin_pending', 'reauth_required'))");
        DB::statement("alter table mail_accounts add constraint mail_accounts_jmap_auth check (jmap_auth is null or jmap_auth in ('oauth', 'token', 'password'))");
        DB::statement("alter table mail_accounts add constraint mail_accounts_smtp_encryption check (smtp_encryption is null or smtp_encryption in ('tls', 'starttls', 'auto'))");
        // The one sending account.
        DB::statement('alter table mail_accounts add constraint mail_accounts_single check (id = 1)');
    }

    public function down(): void
    {
        // Forward only.
    }
};
