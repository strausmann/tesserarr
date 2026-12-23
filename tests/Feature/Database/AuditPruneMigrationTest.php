<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditPruner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| The migration that opens the one exception (ADR-0021) goes forward and back: after down() the log is as strict as
| before (no function, no exception), after up() the exception is back. DDL in PostgreSQL is transactional, so the
| test runs both inside its own transaction.
*/

function pruneMigration(): object
{
    return require base_path('database/migrations/2026_12_23_100000_allow_audit_retention_prune.php');
}

function oneOldEntry(): int
{
    return (int) DB::table('audit_entries')->insertGetId(['occurred_at' => Carbon::now()->subDays(900), 'action' => 'test.aged', 'actor_type' => 'cli']);
}

function functionExists(string $name): bool
{
    return (bool) DB::selectOne('select exists (select 1 from pg_proc where proname = ?) as present', [$name])->present;
}

it('goes back to the strict log and forward to the exception again', function () {
    $id = oneOldEntry();
    expect(functionExists('audit_entries_prune'))->toBeTrue();

    pruneMigration()->down();

    expect(functionExists('audit_entries_prune'))->toBeFalse()
        // Even the cutoff that the exception would accept leaves the entry alone: the trigger is as strict as in the first migration.
        ->and(fn () => DB::transaction(function () {
            DB::statement("select set_config('tesserarr.audit_prune_before', ?, true)", [Carbon::now()->subDays(100)->toIso8601String()]);
            DB::table('audit_entries')->where('action', 'test.aged')->delete();
        }))->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::transaction(fn () => DB::table('audit_entries')->update(['action' => 'x'])))->toThrow(QueryException::class, 'append-only');
    expect(DB::table('audit_entries')->where('id', $id)->exists())->toBeTrue();

    pruneMigration()->up();

    expect(functionExists('audit_entries_prune'))->toBeTrue()
        ->and(app(AuditPruner::class)->prune(Actor::cli('ops'))->deleted)->toBe(1)
        ->and(DB::table('audit_entries')->where('id', $id)->exists())->toBeFalse();
});

it('pins the search_path of both functions and takes the pin away again', function () {
    $pinned = fn (string $name) => DB::selectOne('select proconfig from pg_proc where proname = ?', [$name])->proconfig;

    expect($pinned('audit_entries_append_only'))->toContain('search_path=pg_catalog, pg_temp')
        ->and($pinned('audit_entries_prune'))->toContain('search_path=pg_catalog, pg_temp');

    pruneMigration()->down();
    expect($pinned('audit_entries_append_only'))->toBeNull();
    pruneMigration()->up();
});

it('can run up() twice (migrate:fresh leaves the function behind)', function () {
    pruneMigration()->up();
    pruneMigration()->up();

    expect(functionExists('audit_entries_prune'))->toBeTrue();
});

it('keeps the triggers of the first migration in place', function () {
    $triggers = DB::table('pg_trigger')->where('tgrelid', DB::raw("'audit_entries'::regclass"))->where('tgisinternal', false)->pluck('tgname')->sort()->values()->all();

    expect($triggers)->toBe(['audit_entries_append_only', 'audit_entries_no_truncate']);
});
