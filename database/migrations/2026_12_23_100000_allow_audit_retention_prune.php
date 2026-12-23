<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The one exception to the append-only audit log (ADR-0021): the scheduled prune of audit.retention_days.
 *
 * The database itself decides, not the application:
 *
 * - UPDATE and TRUNCATE stay refused without exception.
 * - A DELETE passes only while the setting tesserarr.audit_prune_before names a cutoff, only for a row older than
 *   that cutoff, and only when the cutoff itself is at least 29 days in the past: the smallest retention the setting
 *   allows (App\Settings\SettingKey::RETENTION_DAYS_MIN, 30 days) less one day of tolerance, so that a clock that
 *   differs by seconds, or a time zone with a clock change, never turns the 30-day case into an error. A malformed
 *   or empty setting is no exception.
 * - audit_entries_prune(cutoff, block) is the one way the application opens the exception: it names the cutoff for
 *   its own transaction only (set_config with is_local), deletes one block of the oldest rows, closes the exception
 *   again and returns how many it deleted. SKIP LOCKED lets two runs work side by side.
 *
 * Both functions pin their search_path to pg_catalog (and the table to its schema, found when the migration runs):
 * a schema of the caller cannot shadow now() or an operator and move the floor (review I1, ADR-0021).
 *
 * Whoever holds the database connection of the application can still call the function or set the setting: the
 * guarantee is against a mistaken query and against anything younger than 29 days, not against the owner of the
 * table, who could drop the triggers as well (ADR-0021, Consequences).
 */
return new class extends Migration
{
    public function up(): void
    {
        // The schema the table lives in, quoted: the prune function names the table with it.
        $schema = (string) DB::selectOne("select n.nspname from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.oid = 'audit_entries'::regclass")->nspname;
        $table = '"'.str_replace('"', '""', $schema).'".audit_entries';

        // The only non-literal part is the schema name of the table, read from the catalog and quoted as an identifier.
        /** @var literal-string $sql */
        $sql = str_replace('__TABLE__', $table, <<<'SQL'
            CREATE OR REPLACE FUNCTION audit_entries_append_only() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                cutoff timestamptz;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    BEGIN
                        cutoff := NULLIF(pg_catalog.current_setting('tesserarr.audit_prune_before', true), '')::timestamptz;
                    EXCEPTION WHEN others THEN
                        cutoff := NULL;
                    END;

                    IF cutoff IS NOT NULL
                        AND cutoff <= pg_catalog.now() - interval '29 days'
                        AND OLD.occurred_at < cutoff THEN
                        RETURN OLD;
                    END IF;
                END IF;

                RAISE EXCEPTION 'audit_entries is append-only: % refused', TG_OP
                    USING ERRCODE = 'insufficient_privilege';
            END;
            $$;

            CREATE OR REPLACE FUNCTION audit_entries_prune(cutoff timestamptz, block integer) RETURNS integer
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                removed integer;
            BEGIN
                IF cutoff IS NULL OR cutoff > pg_catalog.now() - interval '29 days' THEN
                    RAISE EXCEPTION 'audit_entries_prune: the cutoff must be at least 29 days in the past'
                        USING ERRCODE = 'invalid_parameter_value';
                END IF;
                IF block IS NULL OR block < 1 OR block > 10000 THEN
                    RAISE EXCEPTION 'audit_entries_prune: the block size must be 1 to 10000'
                        USING ERRCODE = 'invalid_parameter_value';
                END IF;

                PERFORM pg_catalog.set_config('tesserarr.audit_prune_before', cutoff::text, true);

                WITH doomed AS (
                    SELECT id FROM __TABLE__
                    WHERE occurred_at < cutoff
                    ORDER BY id
                    LIMIT block
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM __TABLE__ a USING doomed d WHERE a.id = d.id;
                GET DIAGNOSTICS removed = ROW_COUNT;

                PERFORM pg_catalog.set_config('tesserarr.audit_prune_before', '', true);

                RETURN removed;
            END;
            $$;
            SQL);
        DB::unprepared($sql);
    }

    public function down(): void
    {
        // Back to the strict log of 2026_11_26_100300: no exception, no function. The triggers stay as they are.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_entries_append_only() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'audit_entries is append-only: % refused', TG_OP
                    USING ERRCODE = 'insufficient_privilege';
            END;
            $$;

            DROP FUNCTION IF EXISTS audit_entries_prune(timestamptz, integer);
            SQL);
    }
};
