<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;

/**
 * The number of an installation (ADR-0034), one row made once. The migration
 * creates it; a restore of a backup older than the number writes the one of
 * the database in use into the copy first, so that the installation keeps it.
 */
final class InstanceIdentity
{
    public const TABLE = 'instance_identity';

    /** Creates the table and its row where they are missing; an existing number stays. */
    public static function ensure(Connection $db, ?string $uuid = null): void
    {
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable(self::TABLE)) {
            $schema->create(self::TABLE, function (Blueprint $table): void {
                $table->smallInteger('id')->primary();
                $table->uuid('instance_uuid');
                $table->timestampTz('created_at');
            });
            $db->statement('alter table instance_identity add constraint instance_identity_single_row check (id = 1)');
        }
        if ($db->table(self::TABLE)->doesntExist()) {
            $db->table(self::TABLE)->insert(['id' => 1, 'instance_uuid' => $uuid ?? (string) Str::uuid(), 'created_at' => now()]);
        }
    }
}
