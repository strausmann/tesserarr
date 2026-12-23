<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Audit;

use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;

/**
 * Deletes the audit entries older than audit.retention_days (ADR-0021), the one exception to the append-only log.
 *
 * The rule that decides what may go lives in the database (migration 2026_12_23_100000): the function
 * audit_entries_prune() refuses a cutoff closer than 30 days, and the trigger lets a DELETE through only for rows
 * older than the cutoff of the running call. This class only asks for it, in blocks, and records the run.
 *
 * - The period is the one in force (SettingsRegistry: an environment override wins over the stored value). A value
 *   that is set but unusable (an override or a stored value outside 30 to 3650, a 0 or text included) is not
 *   replaced by the default here: the run deletes nothing and says why (PruneRefusal). Unclear means keep.
 * - "Older than" is strict: an entry exactly at the edge stays.
 * - Blocks of BATCH entries, at most MAX_BATCHES per run (the rest waits for the next run); each block is its own
 *   statement, so a long backlog never holds one big transaction or one big lock.
 * - A run that deleted something writes one entry, AuditAction::AuditPruned, with the count, the edge and the period,
 *   no content. A run that deleted nothing writes nothing. A run that fails in a later block still records what
 *   the earlier blocks deleted, and lets the error through.
 */
final class AuditPruner
{
    /** Entries per block; the database accepts 1 to 10000. */
    public const BATCH = 1000;

    /** Blocks per run: 500,000 entries; a larger backlog is worked off over several days. */
    public const MAX_BATCHES = 500;

    public function __construct(
        private readonly SettingsRegistry $settings,
        private readonly AuditLogger $audit,
        private readonly ConnectionInterface $db,
        private readonly int $batch = self::BATCH,
        private readonly int $maxBatches = self::MAX_BATCHES,
    ) {}

    public function prune(Actor $actor, bool $dryRun = false): PruneResult
    {
        $setting = $this->settings->resolve(SettingKey::AuditRetentionDays);
        if ($setting->envInvalid) {
            return PruneResult::refused(PruneRefusal::EnvironmentInvalid);
        }
        if ($setting->storedInvalid) {
            return PruneResult::refused(PruneRefusal::StoredInvalid);
        }

        // A resolved value passed the rules of the setting (a whole number from 30 to 3650). Should that ever fail,
        // the database still refuses a cutoff closer than 30 days.
        $days = (int) $setting->value;
        $before = CarbonImmutable::instance(Date::now())->subDays($days)->utc();

        if ($dryRun) {
            return new PruneResult($this->db->table('audit_entries')->where('occurred_at', '<', $before)->count(), $days, $before, dryRun: true);
        }

        $deleted = 0;
        $batches = 0;
        $complete = false;

        try {
            while ($batches < $this->maxBatches) {
                $removed = $this->block($before);
                $batches++;
                $deleted += $removed;

                if ($removed < $this->batch) {
                    $complete = true;
                    break;
                }
            }
        } finally {
            // Also after a failed block: what the earlier ones deleted is not to go unrecorded.
            if ($deleted > 0) {
                $this->audit->record(AuditAction::AuditPruned, $actor, null, [
                    'deleted' => $deleted,
                    'before' => $before->format('Y-m-d\TH:i:s\Z'),
                    'retention_days' => $days,
                ]);
            }
        }

        return new PruneResult($deleted, $days, $before, $batches, $complete);
    }

    private function block(CarbonImmutable $before): int
    {
        $row = $this->db->selectOne(
            'select audit_entries_prune(?::timestamptz, ?) as removed',
            [$before->format('Y-m-d H:i:s.uP'), $this->batch],
        );

        return (int) ($row->removed ?? 0);
    }
}
