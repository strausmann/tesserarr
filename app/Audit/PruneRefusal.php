<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Audit;

/**
 * Why the prune of the audit log deleted nothing although it was asked to (ADR-0021): the retention period is not
 * clear, and an unclear period never deletes.
 */
enum PruneRefusal: string
{
    /** TESSERARR_AUDIT_RETENTION_DAYS is set but is not a whole number from 30 to 3650 (a 0 included). */
    case EnvironmentInvalid = 'environment_invalid';

    /** The stored value is not a whole number from 30 to 3650 (a 0 included). */
    case StoredInvalid = 'stored_invalid';

    /** The database refused the cutoff as closer than 29 days: its clock and the application's differ by about a day or more. */
    case CutoffTooClose = 'cutoff_too_close';
}
