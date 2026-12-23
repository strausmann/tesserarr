<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditPruner;
use App\Audit\PruneRefusal;
use App\Settings\SettingKey;
use App\Settings\Settings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;

/*
| audit.retention_days (ADR-0021): the scheduled prune of the audit log. The clock is fixed so that the edge of
| the period is exact; the test clock never lies after the real one, because the database enforces its own floor of
| 29 days against its own clock.
*/

const PRUNE_NOW = '2026-12-01 12:00:00';

beforeEach(function () {
    Carbon::setTestNow(PRUNE_NOW);
});

/** An entry that happened $days days (and $seconds seconds) before the clock of the test. */
function auditAged(int $days, int $seconds = 0, string $action = 'test.aged'): int
{
    return (int) DB::table('audit_entries')->insertGetId([
        'occurred_at' => Carbon::now()->subDays($days)->subSeconds($seconds),
        'action' => $action,
        'actor_type' => 'cli',
        'actor_label' => 'test',
    ]);
}

function auditIds(string $action = 'test.aged'): array
{
    return DB::table('audit_entries')->where('action', $action)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
}

function pruner(): AuditPruner
{
    return app(AuditPruner::class);
}

it('deletes the entries older than the retention and keeps the others', function () {
    $old = auditAged(366);
    $kept = auditAged(364);

    $result = pruner()->prune(Actor::cli('ops'));

    expect($result->refusal)->toBeNull()
        ->and($result->deleted)->toBe(1)
        ->and($result->days)->toBe(365)
        ->and(auditIds())->toBe([$kept])
        ->and(in_array($old, auditIds(), true))->toBeFalse();
});

it('keeps an entry exactly at the edge and takes the one a second older', function () {
    $edge = auditAged(365);
    $older = auditAged(365, 1);

    pruner()->prune(Actor::cli('ops'));

    // "Older than" is strict: what happened at the very edge is still inside the period.
    expect(auditIds())->toBe([$edge]);
    expect(in_array($older, auditIds(), true))->toBeFalse();
});

it('follows the setting the operator stored', function () {
    app(Settings::class)->set(SettingKey::AuditRetentionDays->value, 60, Actor::cli('ops'));
    $gone = auditAged(61);
    $kept = auditAged(59);

    $result = pruner()->prune(Actor::cli('ops'));

    expect($result->days)->toBe(60)
        ->and(auditIds())->toBe([$kept])
        ->and(in_array($gone, auditIds(), true))->toBeFalse();
});

it('lets the environment override win over the stored value', function () {
    app(Settings::class)->set(SettingKey::AuditRetentionDays->value, 60, Actor::cli('ops'));
    Config::set('tesserarr.setting_env.TESSERARR_AUDIT_RETENTION_DAYS', '120');
    $gone = auditAged(121);
    $kept = auditAged(100);

    $result = pruner()->prune(Actor::cli('ops'));

    expect($result->days)->toBe(120)
        ->and(auditIds())->toBe([$kept])
        ->and(in_array($gone, auditIds(), true))->toBeFalse();
});

it('writes one entry about the run with the count and the edge, never a content', function () {
    auditAged(400);
    auditAged(401);
    auditAged(10);

    pruner()->prune(Actor::cli('ops'));

    $entries = DB::table('audit_entries')->where('action', AuditAction::AuditPruned->value)->get();
    expect($entries)->toHaveCount(1);
    $entry = $entries->first();
    expect($entry->actor_type)->toBe('cli')
        ->and($entry->outcome)->toBe('done')
        ->and(json_decode((string) $entry->context, true))->toEqual([
            'deleted' => 2,
            'retention_days' => 365,
            'before' => Carbon::parse(PRUNE_NOW)->subDays(365)->utc()->format('Y-m-d\TH:i:s\Z'),
        ]);
});

it('writes nothing when there is nothing to delete', function () {
    auditAged(10);

    $result = pruner()->prune(Actor::cli('ops'));

    expect($result->deleted)->toBe(0)
        ->and(DB::table('audit_entries')->where('action', AuditAction::AuditPruned->value)->count())->toBe(0);
});

it('takes a block back when its entry cannot be written, and shows that error', function () {
    // The entry of exactly this action fails; the deletion of its block must go with it. No savepoint of the test
    // around the call: only the block's own transaction may take the deletion back (a failed statement outside it
    // would leave the whole transaction of the test aborted, and the next query would fail).
    DB::statement("alter table audit_entries add constraint test_refuse_prune check (action <> 'audit.prune')");
    $old = auditAged(400);

    $error = null;
    try {
        pruner()->prune(Actor::cli('ops'));
    } catch (QueryException $e) {
        $error = $e;
    }

    expect($error?->getMessage())->toContain('test_refuse_prune')
        ->and(auditIds())->toBe([$old]);
});

it('counts and deletes nothing in a dry run', function () {
    $old = auditAged(400);

    $result = pruner()->prune(Actor::cli('ops'), dryRun: true);

    expect($result->deleted)->toBe(1)
        ->and($result->dryRun)->toBeTrue()
        ->and(auditIds())->toBe([$old])
        ->and(DB::table('audit_entries')->where('action', AuditAction::AuditPruned->value)->count())->toBe(0);
});

it('works through a backlog in blocks', function () {
    $rows = [];
    for ($i = 0; $i < 25; $i++) {
        $rows[] = ['occurred_at' => Carbon::now()->subDays(500), 'action' => 'test.aged', 'actor_type' => 'cli'];
    }
    DB::table('audit_entries')->insert($rows);
    $kept = auditAged(1);

    $result = app(AuditPruner::class, ['batch' => 10])->prune(Actor::cli('ops'));

    expect($result->deleted)->toBe(25)
        ->and($result->batches)->toBe(3)
        ->and($result->complete)->toBeTrue()
        ->and(auditIds())->toBe([$kept])
        // One entry for each block, with the count of that block.
        ->and(DB::table('audit_entries')->where('action', AuditAction::AuditPruned->value)->orderBy('id')->get()
            ->map(fn ($e) => json_decode((string) $e->context, true)['deleted'])->all())->toBe([10, 10, 5]);
});

it('stops at the cap of blocks per run and leaves the rest for the next run', function () {
    DB::statement(
        "insert into audit_entries (occurred_at, action, actor_type) select ?::timestamptz, 'test.aged', 'cli' from generate_series(1, 35)",
        [Carbon::now()->subDays(500)->toIso8601String()],
    );
    $small = fn () => app(AuditPruner::class, ['batch' => 10, 'maxBatches' => 3]);

    $first = $small()->prune(Actor::cli('ops'));
    $second = $small()->prune(Actor::cli('ops'));

    expect($first->deleted)->toBe(30)
        ->and($first->complete)->toBeFalse()
        ->and($second->deleted)->toBe(5)
        ->and($second->complete)->toBeTrue()
        ->and(auditIds())->toBe([]);
});

it('keeps the size of a block and the cap well inside what the database allows', function () {
    expect(AuditPruner::BATCH)->toBeBetween(1, 10000)
        ->and(AuditPruner::MAX_BATCHES)->toBeGreaterThan(0);
});

it('deletes nothing and says why when the retention is not clear', function (Closure $scene, PruneRefusal $why) {
    $old = auditAged(4000);
    $scene();

    $result = pruner()->prune(Actor::cli('ops'));

    expect($result->refusal)->toBe($why)
        ->and($result->deleted)->toBe(0)
        ->and(auditIds())->toBe([$old])
        ->and(DB::table('audit_entries')->where('action', AuditAction::AuditPruned->value)->count())->toBe(0);
})->with([
    'a override that is not a number' => [fn () => Config::set('tesserarr.setting_env.TESSERARR_AUDIT_RETENTION_DAYS', 'forever'), PruneRefusal::EnvironmentInvalid],
    'an override of 0' => [fn () => Config::set('tesserarr.setting_env.TESSERARR_AUDIT_RETENTION_DAYS', '0'), PruneRefusal::EnvironmentInvalid],
    'an override below the minimum' => [fn () => Config::set('tesserarr.setting_env.TESSERARR_AUDIT_RETENTION_DAYS', '1'), PruneRefusal::EnvironmentInvalid],
    'an override above the maximum' => [fn () => Config::set('tesserarr.setting_env.TESSERARR_AUDIT_RETENTION_DAYS', '3651'), PruneRefusal::EnvironmentInvalid],
    'a stored value of 0' => [fn () => DB::table('app_settings')->insert(['key' => SettingKey::AuditRetentionDays->value, 'value' => json_encode(0)]), PruneRefusal::StoredInvalid],
    'a stored value below the minimum' => [fn () => DB::table('app_settings')->insert(['key' => SettingKey::AuditRetentionDays->value, 'value' => json_encode(2)]), PruneRefusal::StoredInvalid],
]);

it('treats an empty override as not set and uses the stored value', function () {
    Config::set('tesserarr.setting_env.TESSERARR_AUDIT_RETENTION_DAYS', '');
    app(Settings::class)->set(SettingKey::AuditRetentionDays->value, 90, Actor::cli('ops'));

    expect(pruner()->prune(Actor::cli('ops'), dryRun: true)->days)->toBe(90);
});

describe('the database refuses everything but the one exception', function () {
    // The floor of 29 days is measured against the clock of the database: these cases use the real one.
    beforeEach(fn () => Carbon::setTestNow());

    it('still refuses a plain DELETE of an old entry', function () {
        auditAged(4000);

        expect(fn () => DB::transaction(fn () => DB::table('audit_entries')->where('action', 'test.aged')->delete()))
            ->toThrow(QueryException::class, 'append-only');
        expect(auditIds())->toHaveCount(1);
    });

    it('still refuses every UPDATE and TRUNCATE, also next to a prune', function () {
        auditAged(4000);
        pruner()->prune(Actor::cli('ops'), dryRun: true);

        expect(fn () => DB::transaction(fn () => DB::table('audit_entries')->update(['action' => 'x'])))->toThrow(QueryException::class, 'append-only');
        expect(fn () => DB::transaction(fn () => DB::statement('truncate audit_entries')))->toThrow(QueryException::class, 'append-only');
    });

    it('refuses a cutoff closer than 29 days, whatever the caller asks', function () {
        $recent = auditAged(10);

        expect(fn () => DB::transaction(fn () => DB::selectOne('select audit_entries_prune(?::timestamptz, 10)', [now()->subDays(10)->toIso8601String()])))
            ->toThrow(QueryException::class, 'at least 29 days');
        expect(fn () => DB::transaction(fn () => DB::selectOne('select audit_entries_prune(?::timestamptz, 10)', [now()->addDay()->toIso8601String()])))
            ->toThrow(QueryException::class, 'at least 29 days');
        expect(auditIds())->toBe([$recent]);
    });

    it('refuses a block size outside 1 to 10000', function (int $batch) {
        expect(fn () => DB::transaction(fn () => DB::selectOne('select audit_entries_prune(?::timestamptz, ?)', [now()->subDays(400)->toIso8601String(), $batch])))
            ->toThrow(QueryException::class, 'block size');
    })->with([0, -1, 10001]);

    it('does not let a forged exception reach an entry newer than its cutoff', function () {
        $fresh = auditAged(40);
        $old = auditAged(400);

        // The most a caller can do without the function: set the setting itself. It names a cutoff; entries at or
        // after it, and every cutoff inside the last 29 days, stay out of reach.
        expect(function () {
            DB::transaction(function () {
                DB::statement("select set_config('tesserarr.audit_prune_before', ?, true)", [now()->subDays(200)->toIso8601String()]);
                DB::table('audit_entries')->where('action', 'test.aged')->delete();
            });
        })->toThrow(QueryException::class, 'append-only');
        expect(auditIds())->toBe([$fresh, $old]);

        expect(function () use ($fresh) {
            DB::transaction(function () use ($fresh) {
                DB::statement("select set_config('tesserarr.audit_prune_before', ?, true)", [now()->subDays(5)->toIso8601String()]);
                DB::table('audit_entries')->where('id', $fresh)->delete();
            });
        })->toThrow(QueryException::class, 'append-only');
        expect(auditIds())->toBe([$fresh, $old]);
    });

    it('closes the exception again after the prune, in the same transaction', function () {
        auditAged(400);

        DB::transaction(function () {
            pruner()->prune(Actor::cli('ops'));
            $another = auditAged(500);

            expect(fn () => DB::transaction(fn () => DB::table('audit_entries')->where('id', $another)->delete()))
                ->toThrow(QueryException::class, 'append-only');
        });
    });

    it('treats a malformed cutoff setting as no exception', function () {
        auditAged(400);

        expect(function () {
            DB::transaction(function () {
                DB::statement("select set_config('tesserarr.audit_prune_before', 'garbage', true)");
                DB::table('audit_entries')->where('action', 'test.aged')->delete();
            });
        })->toThrow(QueryException::class, 'append-only');
    });

    it('keeps the floor of the database one day below the smallest retention the setting allows', function () {
        $migration = (string) file_get_contents(base_path('database/migrations/2026_12_23_100000_allow_audit_retention_prune.php'));

        expect(substr_count($migration, "interval '".(SettingKey::RETENTION_DAYS_MIN - 1)." days'"))->toBe(2)
            ->and($migration)->not->toContain("interval '".SettingKey::RETENTION_DAYS_MIN." days'");
    });

    it('is not moved by a schema of the caller that shadows now()', function () {
        $young = auditAged(3);
        $shadow = function () {
            DB::statement('create schema shadow');
            DB::statement("create function shadow.now() returns timestamptz language sql as 'select ''2100-01-01''::timestamptz'");
            DB::statement('set local search_path = shadow, public, pg_catalog');
        };

        // The trigger: a forged cutoff of three days ago passes its floor only if now() is the shadow one.
        expect(fn () => DB::transaction(function () use ($shadow) {
            $shadow();
            DB::statement("select set_config('tesserarr.audit_prune_before', ?, true)", [Carbon::now()->subDays(1)->toIso8601String()]);
            DB::table('audit_entries')->where('action', 'test.aged')->delete();
        }))->toThrow(QueryException::class, 'append-only');

        // The function: the same shadow must not let a young cutoff through.
        expect(fn () => DB::transaction(function () use ($shadow) {
            $shadow();
            DB::selectOne('select public.audit_entries_prune(?::timestamptz, 10)', [Carbon::now()->subDays(1)->toIso8601String()]);
        }))->toThrow(QueryException::class, 'at least 29 days');

        expect(auditIds())->toBe([$young]);
    });

    it('finds its table whatever search_path the caller has', function () {
        $old = auditAged(400);
        $schema = DB::selectOne('select current_schema() as s')->s;
        $path = DB::selectOne('show search_path')->search_path;

        DB::statement('set local search_path = pg_catalog');
        $removed = DB::selectOne("select \"{$schema}\".audit_entries_prune(?::timestamptz, 10) as removed", [Carbon::now()->subDays(365)->toIso8601String()])->removed;
        DB::selectOne("select set_config('search_path', ?, true)", [$path]);

        expect($removed)->toBe(1)
            ->and(in_array($old, auditIds(), true))->toBeFalse();
    });

    it('accepts a retention of 30 days when the application clock is half a day ahead of the database', function () {
        $gone = auditAged(40);
        Carbon::setTestNow(Carbon::now()->addHours(12));

        $result = pruner()->prune(Actor::cli('ops'));

        expect($result->refusal)->toBeNull()
            ->and($result->days)->toBe(365);
        app(Settings::class)->set(SettingKey::AuditRetentionDays->value, 30, Actor::cli('ops'));
        $result = pruner()->prune(Actor::cli('ops'));

        expect($result->refusal)->toBeNull()
            ->and($result->deleted)->toBe(1)
            ->and(in_array($gone, auditIds(), true))->toBeFalse();
    });

    it('says why, and not with a raw SQL error, when the clocks are far apart', function () {
        $kept = auditAged(40);
        app(Settings::class)->set(SettingKey::AuditRetentionDays->value, 30, Actor::cli('ops'));
        Carbon::setTestNow(Carbon::now()->addDays(5));

        $result = pruner()->prune(Actor::cli('ops'));

        expect($result->refusal)->toBe(PruneRefusal::CutoffTooClose)
            ->and($result->deleted)->toBe(0)
            ->and(auditIds())->toBe([$kept]);
    });
});

it('is the only code that reaches the exception', function () {
    // A source guard: it reads text, not meaning, so a comment or a string that names the function counts as a use. It
    // exists because the exception cannot be tested from outside (any code holding the connection can call the
    // function, so no behaviour test can show that nobody does). A new place that has to name it is added to
    // $allowed, with the reason, in the pull request that needs it.
    $allowed = [
        'app/Audit/AuditPruner.php',
        'database/migrations/2026_12_23_100000_allow_audit_retention_prune.php',
    ];
    $directories = array_filter(
        array_map(fn (string $d) => base_path($d), ['app', 'bootstrap', 'config', 'database', 'packages', 'resources', 'routes']),
        'is_dir',
    );
    $found = [];
    foreach ((new Finder)->files()->in($directories)->name('*.php') as $file) {
        $relative = str_replace(base_path().'/', '', $file->getPathname());
        foreach (explode("\n", $file->getContents()) as $number => $line) {
            if (! in_array($relative, $allowed, true) && preg_match('/audit_entries_prune|audit_prune_before/', $line) === 1) {
                $found[] = $relative.':'.($number + 1);
            }
        }
    }

    expect($found)->toBe([], 'unexpected user of the prune exception: '.implode(', ', $found));
});
