<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Sweep;

use Illuminate\Support\Facades\DB;

/**
 * Searches every text-like column of every table for a piece of text, in
 * every form of Forms (plain, URL-encoded, Base64 in three alignments).
 *
 * The columns come from information_schema, not from a list kept by hand: a
 * table or a column that a later task adds is searched without anybody
 * remembering to add it. The types are text, character, character varying,
 * json, jsonb and arrays of them (cast to text), and bytea (shown as text:
 * encode(column, 'escape')).
 *
 * What it does not see: a value an application encrypted with a key (that is
 * the point), and a value a database splits over several columns.
 */
final class TableSweeper
{
    private const TYPES = ['text', 'character', 'character varying', 'json', 'jsonb', 'bytea', 'ARRAY'];

    /**
     * Where $needle sits, as "table.column (form, n rows)". Empty when nowhere.
     *
     * @param  list<string>|null  $onlyTables  limit the search to these tables
     * @return list<string>
     */
    public static function find(string $needle, ?array $onlyTables = null): array
    {
        return self::scan([$needle], $onlyTables)[$needle] ?? [];
    }

    /**
     * Searches for several needles in one pass over the tables.
     *
     * @param  list<string>  $needles
     * @param  list<string>|null  $onlyTables
     * @return array<string, list<string>> hits by needle (only needles with a hit)
     */
    public static function scan(array $needles, ?array $onlyTables = null): array
    {
        $hits = [];
        foreach (self::columns($onlyTables) as [$table, $column, $type]) {
            $expression = self::expression($column, $type);

            // One query per column asks whether anything matches at all; only then is each needle looked at.
            $patterns = [];
            foreach ($needles as $needle) {
                foreach (Forms::of($needle) as $form) {
                    $patterns[] = '%'.self::escapeLike($form).'%';
                }
            }
            $any = DB::selectOne(
                "select exists (select 1 from \"{$table}\" where {$expression} ilike any (?::text[])) as hit",
                [self::pgArray($patterns)],
            );
            if (! $any->hit) {
                continue;
            }

            foreach ($needles as $needle) {
                foreach (Forms::of($needle) as $name => $form) {
                    // Base64 keeps the case of its characters; a case-blind match would find strangers.
                    $operator = $name === 'plain' || $name === 'url-encoded' ? 'ilike' : 'like';
                    $row = DB::selectOne(
                        "select count(*) as n from \"{$table}\" where {$expression} {$operator} ?",
                        ['%'.self::escapeLike($form).'%'],
                    );
                    if ((int) $row->n > 0) {
                        $hits[$needle][] = sprintf('%s.%s (%s, %d row%s)', $table, $column, $name, $row->n, (int) $row->n === 1 ? '' : 's');
                    }
                }
            }
        }

        return $hits;
    }

    /**
     * The text-like columns of the base tables of the current schema.
     *
     * @param  list<string>|null  $onlyTables
     * @return list<array{0: string, 1: string, 2: string}> table, column, data type
     */
    public static function columns(?array $onlyTables = null): array
    {
        $rows = DB::select(
            "select c.table_name, c.column_name, c.data_type
               from information_schema.columns c
               join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name
              where c.table_schema = current_schema() and t.table_type = 'BASE TABLE' and c.data_type = any (?::text[])
              order by c.table_name, c.ordinal_position",
            [self::pgArray(self::TYPES)],
        );

        $columns = [];
        foreach ($rows as $row) {
            if ($onlyTables === null || in_array($row->table_name, $onlyTables, true)) {
                $columns[] = [$row->table_name, $row->column_name, $row->data_type];
            }
        }

        return $columns;
    }

    private static function expression(string $column, string $type): string
    {
        return $type === 'bytea'
            ? "encode(\"{$column}\", 'escape')"
            : "\"{$column}\"::text";
    }

    private static function escapeLike(string $text): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
    }

    /** @param  list<string>  $values */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $values)).'}';
    }
}
