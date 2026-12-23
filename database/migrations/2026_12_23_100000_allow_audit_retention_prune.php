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
 *   that cutoff, and only when the cutoff itself is at least 30 days in the past (the smallest retention the
 *   setting allows, App\Settings\SettingKey::RETENTION_DAYS_MIN). A malformed or empty setting is no exception.
 * - audit_entries_prune(cutoff, block) is the one way the application opens the exception: it names the cutoff for
 *   its own transaction only (set_config with is_local), deletes one block of the oldest rows, closes the exception
 *   again and returns how many it deleted. SKIP LOCKED lets two runs work side by side.
 *
 * Whoever holds the database connection of the application can still call the function or set the setting: the
 * guarantee is against a mistaken query and against anything younger than 30 days, not against the owner of the
 * table, who could drop the triggers as well (ADR-0021, Consequences).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_entries_append_only() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                cutoff timestamptz;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    BEGIN
                        cutoff := NULLIF(current_setting('tesserarr.audit_prune_before', true), '')::timestamptz;
                    EXCEPTION WHEN others THEN
                        cutoff := NULL;
                    END;

                    IF cutoff IS NOT NULL
                        AND cutoff <= now() - interval '30 days'
                        AND OLD.occurred_at < cutoff THEN
                        RETURN OLD;
                    END IF;
                END IF;

                RAISE EXCEPTION 'audit_entries is append-only: % refused', TG_OP
                    USING ERRCODE = 'insufficient_privilege';
            END;
            $$;

            CREATE OR REPLACE FUNCTION audit_entries_prune(cutoff timestamptz, block integer) RETURNS integer
            LANGUAGE plpgsql AS $$
            DECLARE
                removed integer;
            BEGIN
                IF cutoff IS NULL OR cutoff > now() - interval '30 days' THEN
                    RAISE EXCEPTION 'audit_entries_prune: the cutoff must be at least 30 days in the past'
                        USING ERRCODE = 'invalid_parameter_value';
                END IF;
                IF block IS NULL OR block < 1 OR block > 10000 THEN
                    RAISE EXCEPTION 'audit_entries_prune: the block size must be 1 to 10000'
                        USING ERRCODE = 'invalid_parameter_value';
                END IF;

                PERFORM set_config('tesserarr.audit_prune_before', cutoff::text, true);

                WITH doomed AS (
                    SELECT id FROM audit_entries
                    WHERE occurred_at < cutoff
                    ORDER BY id
                    LIMIT block
                    FOR UPDATE SKIP LOCKED
                )
                DELETE FROM audit_entries a USING doomed d WHERE a.id = d.id;
                GET DIAGNOSTICS removed = ROW_COUNT;

                PERFORM set_config('tesserarr.audit_prune_before', '', true);

                RETURN removed;
            END;
            $$;
            SQL);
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
