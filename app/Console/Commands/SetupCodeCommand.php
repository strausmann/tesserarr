<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Invitations\SetupCode;
use Illuminate\Console\Command;

/**
 * Prints a new setup code for the first run (task 11) and revokes the older
 * one. Only while no operator exists; afterwards the first run is closed.
 */
final class SetupCodeCommand extends Command
{
    protected $signature = 'tesserarr:setup-code';

    protected $description = 'First run: print a new one-time setup code (only while no operator exists)';

    public function handle(SetupCode $setup): int
    {
        $code = $setup->issue(Actor::console());
        if ($code === null) {
            $this->error('An operator exists: the first run is closed, no setup code is made.');

            return self::FAILURE;
        }

        $this->info(sprintf('Setup code, valid for %d hours and once (an older code no longer works):', SetupCode::VALID_HOURS));
        $this->line($code);
        $this->line('Open Tesserarr in the browser and enter it to become the first operator.');

        return self::SUCCESS;
    }
}
