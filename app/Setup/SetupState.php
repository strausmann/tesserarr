<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Setup;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Mfa\LiveSession;
use Illuminate\Database\ConnectionInterface;

/**
 * What the operator decided about the setup checklist (table `setup_state`,
 * one row): which optional steps they skipped and whether they hid the card
 * on the start page. Nothing here says a step is done; that is read from the
 * real state (SetupChecklist).
 *
 * Every change is logged with the step, never with anything else. Reads go to
 * the database each time; nothing is kept between requests.
 */
final class SetupState
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The steps the operator skipped.
     *
     * @return list<SetupStep>
     */
    public function skipped(): array
    {
        $raw = $this->db->table('setup_state')->where('id', 1)->value('skipped_steps');
        $names = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : [];

        $steps = [];
        foreach (is_array($names) ? $names : [] as $name) {
            $step = is_string($name) ? SetupStep::tryFrom($name) : null;
            if ($step !== null) {
                $steps[] = $step;
            }
        }

        return $steps;
    }

    /**
     * Skips an optional step.
     *
     * @throws StepNotSkippable for a step the first run needs
     */
    public function skip(SetupStep $step, Actor $by): void
    {
        if (! $step->optional()) {
            throw new StepNotSkippable($step);
        }

        $this->db->transaction(function () use ($step, $by): void {
            LiveSession::lockActor();
            $this->ensureRow();
            $this->db->table('setup_state')->where('id', 1)->lockForUpdate()->value('id');
            $names = array_map(fn (SetupStep $s) => $s->value, $this->skipped());
            if (! in_array($step->value, $names, true)) {
                $names[] = $step->value;
                $this->db->table('setup_state')->where('id', 1)->update(['skipped_steps' => json_encode($names, JSON_THROW_ON_ERROR)]);
            }
            $this->audit->record(AuditAction::SetupStepSkipped, $by, null, ['step' => $step->value]);
        });
    }

    /** Whether the operator hid the card on the start page. */
    public function dismissed(): bool
    {
        return $this->db->table('setup_state')->where('id', 1)->whereNotNull('dismissed_at')->exists();
    }

    public function dismiss(Actor $by): void
    {
        $this->setDismissed(true, $by);
    }

    public function restore(Actor $by): void
    {
        $this->setDismissed(false, $by);
    }

    /**
     * Notes that the checklist was seen complete (and clears the note when it
     * is not any more). A note for the operator; nothing reads it back to
     * decide a step.
     */
    public function recordCompletion(bool $complete): void
    {
        $this->ensureRow();
        $row = $this->db->table('setup_state')->where('id', 1);
        $complete
            ? (clone $row)->whereNull('completed_at')->update(['completed_at' => now()])
            : (clone $row)->whereNotNull('completed_at')->update(['completed_at' => null]);
    }

    private function setDismissed(bool $dismissed, Actor $by): void
    {
        $this->db->transaction(function () use ($dismissed, $by): void {
            LiveSession::lockActor();
            $this->ensureRow();
            $this->db->table('setup_state')->where('id', 1)->update(['dismissed_at' => $dismissed ? now() : null]);
            $this->audit->record($dismissed ? AuditAction::SetupDismissed : AuditAction::SetupRestored, $by);
        });
    }

    private function ensureRow(): void
    {
        $this->db->table('setup_state')->insertOrIgnore(['id' => 1, 'skipped_steps' => '[]']);
    }
}
