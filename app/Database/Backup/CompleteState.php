<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The migrations that had run when the database last was complete: one row,
 * written by tesserarr:migrate at the end of every run with nothing left to
 * migrate. When the migrations that have run differ from it, an upgrade
 * stopped half-way.
 *
 * The row lives in the database it describes, so every dump carries it and a
 * restored database is judged by its own state. The table is made here and not
 * by a migration: it has to exist before the first pending migration runs.
 */
final class CompleteState
{
    private const TABLE = 'tesserarr_schema_state';

    /** @return list<string>|null null when nothing was recorded yet */
    public function recorded(): ?array
    {
        if (! Schema::hasTable(self::TABLE)) {
            return null;
        }
        $value = DB::table(self::TABLE)->where('id', 1)->value('migrations');
        if (! is_string($value)) {
            return null;
        }
        $names = json_decode($value, true);

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : null;
    }

    /** @param  list<string>  $ran  the migrations that have run */
    public function record(array $ran): void
    {
        // One transaction, so that a refused row leaves neither an empty table
        // nor, inside an outer transaction, an aborted one.
        DB::transaction(function () use ($ran): void {
            DB::statement(sprintf(
                'create table if not exists %s (id smallint primary key check (id = 1), migrations jsonb not null, recorded_at timestamptz not null default now())',
                self::TABLE,
            ));
            DB::statement(sprintf(
                'insert into %s (id, migrations) values (1, ?::jsonb) on conflict (id) do update set migrations = excluded.migrations, recorded_at = now()',
                self::TABLE,
            ), [json_encode(self::sorted($ran), JSON_THROW_ON_ERROR)]);
        });
    }

    /**
     * @param  list<string>  $recorded
     * @param  list<string>  $ran
     */
    public static function matches(array $recorded, array $ran): bool
    {
        return self::sorted($recorded) === self::sorted($ran);
    }

    /** Whether the database holds anything besides the bookkeeping of migrations. */
    public function holdsData(): bool
    {
        return DB::selectOne(
            'select 1 as found from information_schema.tables where table_schema = current_schema() and table_name not in (?, ?) limit 1',
            ['migrations', self::TABLE],
        ) !== null;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
