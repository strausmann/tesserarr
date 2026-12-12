<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The OIDC providers an operator configured (task 13, Spec 16.14): any
 * number in parallel, each with its own button on the sign-in page, its own
 * client and its own trust in the provider's second factor (Spec 9.3).
 *
 * An identity names its provider by the id (`identities.provider_key` =
 * `oidc:<id>`), never by the slug, so renaming a provider keeps its
 * identities. `client_secret` is encrypted with the application key.
 * `auto_link_by_verified_email` (Spec 16.17 a, K26) is off by default. The
 * optional logo lives in `oidc_provider_logos` (uploaded, operator ruling
 * 08.12.2026; it replaces the logo address of K26).
 *
 * `identities.requires_own_factor` marks an identity that was bound through
 * the confirmed address (auto-link) and has not yet been followed by the
 * account's own second factor: until then every sign-in through it needs
 * that factor, whatever the provider's trust setting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oidc_providers', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('display_name', 80);
            $table->string('issuer', 2048);
            $table->string('client_id', 255);
            $table->text('client_secret')->nullable();
            $table->string('scopes', 255)->default('openid email profile');
            $table->boolean('enabled')->default(false);
            $table->string('mfa_trust', 32)->default('require_own');
            $table->unsignedInteger('max_age')->default(300);
            $table->integer('sort_order')->default(0);
            $table->boolean('auto_link_by_verified_email')->default(false);
            $table->timestamps();
        });

        // The logo of a provider (operator ruling 08.12.2026): uploaded and
        // served by Tesserarr, never loaded from another site. Kept in the
        // database (the image has no data volume, and pg_dump backs it up);
        // addressed by its SHA-256, so a new logo has a new address.
        Schema::create('oidc_provider_logos', function (Blueprint $table) {
            $table->foreignId('oidc_provider_id')->primary()->constrained('oidc_providers')->cascadeOnDelete();
            $table->binary('content');
            $table->string('content_type', 16);
            $table->char('sha256', 64)->index();
            $table->timestamps();
        });

        Schema::table('identities', function (Blueprint $table) {
            $table->boolean('requires_own_factor')->default(false);
        });
    }

    public function down(): void
    {
        // Forward only: a release is rolled back with the backup of tesserarr:migrate.
    }
};
