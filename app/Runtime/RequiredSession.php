<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Contracts\Config\Repository;

/**
 * The sessions of the central instance are rows of the sessions table, and nothing else: a save merges into the row
 * and never brings an ended session back (ADR-0043). A satellite keeps no sessions (RoleBoot).
 */
final class RequiredSession
{
    /** What is wrong with the configured session store, or null. `array` only on a developer's machine and in tests. */
    public static function problem(Repository $config, string $environment): ?string
    {
        $supported = ['database', ...(in_array($environment, ['local', 'testing'], true) ? ['array'] : [])];

        return in_array($config->get('session.driver'), $supported, true)
            ? null
            : 'SESSION_DRIVER must be database: remove the variable or set it to database.';
    }
}
