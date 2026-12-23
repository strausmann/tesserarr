<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditPruner;
use App\Settings\SettingsRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/*
| tesserarr:audit:prune (ADR-0021): the console door of the scheduled prune. The cases of the rule itself (the edge
| of the period, the setting, the environment, the floor of the database) are in tests/Feature/Audit/RetentionPruneTest.php.
*/

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 12:00:00');
});

function oldAuditEntries(int $count): void
{
    $rows = [];
    for ($i = 0; $i < $count; $i++) {
        $rows[] = ['occurred_at' => Carbon::now()->subDays(400), 'action' => 'test.aged', 'actor_type' => 'cli'];
    }
    DB::table('audit_entries')->insert($rows);
}

it('prunes, says how many and leaves one entry of the console', function () {
    oldAuditEntries(3);

    $this->artisan('tesserarr:audit:prune')
        ->expectsOutputToContain('3 audit entries older than 365 days deleted')
        ->assertSuccessful();

    $entry = DB::table('audit_entries')->where('action', AuditAction::AuditPruned->value)->sole();
    expect($entry->actor_type)->toBe('cli')
        ->and(DB::table('audit_entries')->where('action', 'test.aged')->count())->toBe(0);
});

it('stays quiet in the log when there is nothing to prune', function () {
    $this->artisan('tesserarr:audit:prune')->expectsOutputToContain('0 audit entries')->assertSuccessful();

    expect(DB::table('audit_entries')->where('action', AuditAction::AuditPruned->value)->count())->toBe(0);
});

it('counts and deletes nothing with --dry-run', function () {
    oldAuditEntries(2);

    $this->artisan('tesserarr:audit:prune', ['--dry-run' => true])
        ->expectsOutputToContain('2 audit entries older than 365 days would be deleted')
        ->assertSuccessful();

    expect(DB::table('audit_entries')->where('action', 'test.aged')->count())->toBe(2);
});

it('fails with a reason and deletes nothing when the override is not clear', function () {
    oldAuditEntries(1);
    Config::set('tesserarr.setting_env.TESSERARR_AUDIT_RETENTION_DAYS', '0');

    $this->artisan('tesserarr:audit:prune')
        ->expectsOutputToContain('TESSERARR_AUDIT_RETENTION_DAYS')
        ->assertFailed();

    expect(DB::table('audit_entries')->where('action', 'test.aged')->count())->toBe(1);
});

it('fails with a reason, not a SQL error, when the database refuses the cutoff as too recent', function () {
    oldAuditEntries(1);
    // The real clock first (the file fixes one): the floor of the database is measured against its own.
    Carbon::setTestNow();
    Carbon::setTestNow(Carbon::now()->addDays(5));
    Config::set('tesserarr.setting_env.TESSERARR_AUDIT_RETENTION_DAYS', '30');

    $this->artisan('tesserarr:audit:prune')->expectsOutputToContain('clock')->assertFailed();
});

it('says when the cap of blocks stopped the run', function () {
    oldAuditEntries(5);
    app()->bind(AuditPruner::class, fn () => new AuditPruner(
        app(SettingsRegistry::class), app(AuditLogger::class), app('db.connection'), batch: 2, maxBatches: 1,
    ));

    $this->artisan('tesserarr:audit:prune')->expectsOutputToContain('more are left for the next run')->assertSuccessful();

    expect(DB::table('audit_entries')->where('action', 'test.aged')->count())->toBe(3);
});

it('records what was deleted when a later block fails, and lets the error through', function () {
    oldAuditEntries(5);
    $statements = 0;
    DB::beforeExecuting(function (string $query) use (&$statements) {
        if (str_contains($query, 'audit_entries_prune') && ++$statements === 2) {
            throw new RuntimeException('database went away');
        }
    });
    app()->bind(AuditPruner::class, fn () => new AuditPruner(
        app(SettingsRegistry::class), app(AuditLogger::class), app('db.connection'), batch: 2, maxBatches: 10,
    ));

    expect(fn () => $this->artisan('tesserarr:audit:prune')->run())->toThrow(RuntimeException::class, 'database went away');

    $entry = DB::table('audit_entries')->where('action', AuditAction::AuditPruned->value)->sole();
    expect(json_decode((string) $entry->context, true)['deleted'])->toBe(2)
        ->and(DB::table('audit_entries')->where('action', 'test.aged')->count())->toBe(3);
});

it('is scheduled daily on the central instance, one run at a time', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'tesserarr:audit:prune'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('17 3 * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});
