<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Setup;

/**
 * One line of the checklist: the step, where it stands, whether it must be
 * done for the first run to count as complete, and the page that does it
 * (a path of this application, never a full address).
 *
 * `allowed` says whether the account asking may do the step (the permissions
 * of the page it opens); the console, which counts as the operator, is
 * always allowed.
 */
final readonly class StepStatus
{
    public function __construct(
        public SetupStep $step,
        public StepState $state,
        public bool $required,
        public string $href,
        public bool $allowed = true,
    ) {}

    /** Still to do: not done, not skipped and not out of scope. */
    public function isOpen(): bool
    {
        return $this->state === StepState::Open;
    }

    /** @return array{step: string, state: string, required: bool, href: string} */
    public function toArray(): array
    {
        return [
            'step' => $this->step->value,
            'state' => $this->state->value,
            'required' => $this->required,
            'href' => $this->href,
        ];
    }
}
