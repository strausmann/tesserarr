<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\AuditPruner;
use App\Audit\PruneRefusal;
use App\Settings\SettingKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes the audit entries older than audit.retention_days (ADR-0021). The scheduler runs it daily; an operator can
 * run it by hand, or with --dry-run to see how many entries would go. Prints and logs counts only.
 */
final class AuditPrune extends Command
{
    protected $signature = 'tesserarr:audit:prune
        {--dry-run : count what would be deleted, delete nothing}';

    protected $description = 'Delete audit log entries older than the retention period (audit.retention_days)';

    public function handle(AuditPruner $pruner): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $pruner->prune(Actor::console(), $dryRun);

        if ($result->refusal !== null) {
            $this->error(match ($result->refusal) {
                PruneRefusal::EnvironmentInvalid => SettingKey::AuditRetentionDays->env().' is set to something other than a whole number of days from '.SettingKey::RETENTION_DAYS_MIN.' to '.SettingKey::RETENTION_DAYS_MAX.'. Nothing was deleted. Fix or remove it.',
                PruneRefusal::CutoffTooClose => 'The database refused the cutoff as too recent: its clock and the clock of this server differ by about a day or more. Check the time of both. Nothing more was deleted.',
                PruneRefusal::StoredInvalid => 'The stored audit retention is not a whole number of days from '.SettingKey::RETENTION_DAYS_MIN.' to '.SettingKey::RETENTION_DAYS_MAX.'. Nothing was deleted. Set it again with tesserarr:settings:set audit.retention_days.',
            });
            Log::warning('tesserarr:audit:prune refused', ['reason' => $result->refusal->value]);

            return self::FAILURE;
        }

        $this->line(sprintf(
            '%d audit entries older than %d days %s',
            $result->deleted,
            $result->days,
            $dryRun ? 'would be deleted' : 'deleted',
        ));
        if (! $result->complete) {
            $this->line('The cap of blocks for one run was reached; more are left for the next run.');
        }

        Log::info('tesserarr:audit:prune', ['dry_run' => $dryRun, 'deleted' => $result->deleted, 'days' => $result->days, 'complete' => $result->complete]);

        return self::SUCCESS;
    }
}
