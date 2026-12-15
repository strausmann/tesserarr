<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Setup;

/**
 * Where a step of the setup checklist stands (task 22a). `done` and `open` are
 * read from the real state; `skipped` is the operator's decision about an
 * optional step that is still open; `not_applicable` is a step that does not
 * apply to this instance.
 */
enum StepState: string
{
    case Done = 'done';
    case Open = 'open';
    case Skipped = 'skipped';
    case NotApplicable = 'not_applicable';
}
