<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Setup;

/**
 * "3 of 7" and what comes next, read from the lines of the checklist (task
 * 22a). A step that does not apply is not counted; one that is done or that
 * the operator skipped counts as handled. The first run is complete when no
 * required step is open: optional ones may stay open.
 */
final readonly class SetupProgress
{
    public function __construct(
        public int $done,
        public int $total,
        public ?SetupStep $next,
        public bool $complete,
    ) {}

    /** @param  list<StepStatus>  $statuses */
    public static function of(array $statuses): self
    {
        $applicable = array_values(array_filter($statuses, fn (StepStatus $s) => $s->state !== StepState::NotApplicable));
        $open = array_values(array_filter($applicable, fn (StepStatus $s) => $s->isOpen()));

        // The next step is one the account can do; when it can do none, the first open one is named anyway.
        $next = null;
        foreach ($open as $status) {
            $next ??= $status;
            if ($status->allowed) {
                $next = $status;
                break;
            }
        }

        return new self(
            count($applicable) - count($open),
            count($applicable),
            $next?->step,
            array_filter($open, fn (StepStatus $s) => $s->required) === [],
        );
    }

    /** @return array{done: int, total: int} */
    public function toArray(): array
    {
        return ['done' => $this->done, 'total' => $this->total];
    }
}
