<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditPruner;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| The scheduled prune of the audit log next to other writers (ADR-0021). The rows are committed, because a second
| connection only sees committed rows. The audit log refuses TRUNCATE and is left out of the truncation, so the
| cases count only their own action and remove what they made through the prune itself.
*/

const PRUNE_RACE_ACTION = 'test.prune_race';

function secondConnection(): ConnectionInterface
{
    config(['database.connections.prune_other' => config('database.connections.'.config('database.default'))]);
    DB::purge('prune_other');

    return DB::connection('prune_other');
}

function raceEntries(int $count, int $days): void
{
    $rows = [];
    for ($i = 0; $i < $count; $i++) {
        $rows[] = ['occurred_at' => Carbon::now()->subDays($days), 'action' => PRUNE_RACE_ACTION, 'actor_type' => 'cli'];
    }
    DB::table('audit_entries')->insert($rows);
}

function raceLeft(): int
{
    return DB::table('audit_entries')->where('action', PRUNE_RACE_ACTION)->count();
}

afterEach(function () {
    // Left over from a failed case: the old entries of this case go through the prune.
    app(AuditPruner::class)->prune(Actor::cli('test'));
    DB::purge('prune_other');
});

it('lets two runs work side by side without waiting for each other or deleting a row twice', function () {
    raceEntries(10, 4000);
    $other = secondConnection();
    $other->statement("set statement_timeout = '20s'");
    DB::statement("set statement_timeout = '20s'");

    // The first run holds three entries in an open transaction (what a run in the middle of a block does).
    $other->beginTransaction();
    $held = $other->selectOne('select audit_entries_prune(?::timestamptz, 3) as removed', [Carbon::now()->subDays(365)->toIso8601String()])->removed;

    // The second run does not wait for them (no lock timeout) and deletes the other seven.
    $second = app(AuditPruner::class, ['batch' => 4])->prune(Actor::cli('ops'));

    $other->commit();
    $third = app(AuditPruner::class)->prune(Actor::cli('ops'));

    expect($held)->toBe(3)
        ->and($second->deleted)->toBe(7)
        ->and($third->deleted)->toBe(0)
        ->and(raceLeft())->toBe(0);
});

it('never deletes an entry that is written while the run is working', function () {
    raceEntries(6, 4000);
    $other = secondConnection();
    $written = null;
    $blocks = 0;

    // After the first block, another connection commits a new entry, the way the application does at any moment.
    DB::listen(function ($query) use ($other, &$written, &$blocks) {
        if (str_contains($query->sql, 'audit_entries_prune') && ++$blocks === 1) {
            $written = (int) $other->table('audit_entries')->insertGetId(['action' => PRUNE_RACE_ACTION, 'actor_type' => 'cli', 'occurred_at' => Carbon::now()]);
        }
    });

    $result = app(AuditPruner::class, ['batch' => 2])->prune(Actor::cli('ops'));

    expect($result->deleted)->toBe(6)
        ->and($result->batches)->toBeGreaterThan(1)
        ->and($written)->not->toBeNull()
        ->and(DB::table('audit_entries')->where('id', $written)->exists())->toBeTrue();

    // And the entry the database stamps itself (no time given) is just as safe.
    $stamped = (int) $other->table('audit_entries')->insertGetId(['action' => PRUNE_RACE_ACTION, 'actor_type' => 'cli']);
    app(AuditPruner::class)->prune(Actor::cli('ops'));
    expect(DB::table('audit_entries')->where('id', $stamped)->exists())->toBeTrue();
});
