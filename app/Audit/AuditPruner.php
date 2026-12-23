<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Audit;

use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;

/**
 * Deletes the audit entries older than audit.retention_days (ADR-0021), the one exception to the append-only log.
 *
 * The rule that decides what may go lives in the database (migration 2026_12_23_100000): the function
 * audit_entries_prune() refuses a cutoff closer than 29 days, and the trigger lets a DELETE through only for rows
 * older than the cutoff of the running call. This class only asks for it, in blocks, and records the run.
 *
 * - The period is the one in force (SettingsRegistry: an environment override wins over the stored value). A value
 *   that is set but unusable (an override or a stored value outside 30 to 3650, a 0 or text included) is not
 *   replaced by the default here: the run deletes nothing and says why (PruneRefusal). Unclear means keep.
 * - "Older than" is strict: an entry exactly at the edge stays.
 * - Blocks of BATCH entries, at most MAX_BATCHES per run (the rest waits for the next run); each block is its own
 *   statement, so a long backlog never holds one big transaction or one big lock.
 * - Each block that deleted something writes one entry, AuditAction::AuditPruned, with the count of the block, the edge
 *   and the period, no content, in the same transaction as the block: no deletion without its entry, and an entry that
 *   cannot be written takes the block back and shows its own error. A run that deleted nothing writes nothing.
 * - The cutoff is computed from the application clock; the database accepts it down to 29 days (the setting's
 *   30 days less one day of tolerance). Should it still refuse (clocks far apart), the run says so
 *   (PruneRefusal::CutoffTooClose) instead of ending in a raw SQL error.
 */
final class AuditPruner
{
    /** Entries per block; the database accepts 1 to 10000. */
    public const BATCH = 1000;

    /** Blocks per run: 500,000 entries; a larger backlog is worked off over several days. */
    public const MAX_BATCHES = 500;

    /** SQLSTATE 22023, invalid_parameter_value: what audit_entries_prune raises for a cutoff that is too close. */
    private const CUTOFF_REFUSED = '22023';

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
        // the database still refuses a cutoff closer than 29 days.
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
                $removed = $this->block($before, $days, $actor);
                $batches++;
                $deleted += $removed;

                if ($removed < $this->batch) {
                    $complete = true;
                    break;
                }
            }
        } catch (QueryException $e) {
            // The database refused the cutoff as too close (its clock and the application's differ by more than the
            // tolerance): say so instead of a raw SQL error. Anything else is a real failure and goes through.
            if ($e->getCode() !== self::CUTOFF_REFUSED || ! str_contains($e->getMessage(), 'the cutoff must be')) {
                throw $e;
            }

            return new PruneResult($deleted, $days, $before, $batches, false, refusal: PruneRefusal::CutoffTooClose);
        }

        return new PruneResult($deleted, $days, $before, $batches, $complete);
    }

    /**
     * One block and its entry in ONE transaction: a block never stays deleted without the entry that says so, however
     * the process ends (a kill, a lost connection, a refused entry). The entry of a block with nothing in it is not written.
     */
    private function block(CarbonImmutable $before, int $days, Actor $actor): int
    {
        return $this->db->transaction(function () use ($before, $days, $actor): int {
            $row = $this->db->selectOne(
                'select audit_entries_prune(?::timestamptz, ?) as removed',
                [$before->format('Y-m-d H:i:s.uP'), $this->batch],
            );
            $removed = (int) ($row->removed ?? 0);

            if ($removed > 0) {
                $this->audit->record(AuditAction::AuditPruned, $actor, null, [
                    'deleted' => $removed,
                    'before' => $before->format('Y-m-d\TH:i:s\Z'),
                    'retention_days' => $days,
                ]);
            }

            return $removed;
        });
    }
}
