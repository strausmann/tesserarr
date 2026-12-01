<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Identity\PlaceholderHash;
use App\Invitations\SetupCode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Runs once when the web process of the central instance starts
 * (docker/entrypoint.sh, before the server):
 *
 * - makes the placeholder hash of the sign-in with the current cost
 *   (PlaceholderHash), so the first failed sign-in does not pay for it;
 * - while no operator exists and no setup code is valid, writes a new one
 *   to the log (task 11); a valid one is kept (a restart or a second
 *   instance does not revoke it); once the first run is closed, revokes any
 *   open code and writes none.
 */
final class StartCommand extends Command
{
    protected $signature = 'tesserarr:start';

    protected $description = 'Start of the web process: warm the sign-in, write the setup code of the first run to the log';

    public function handle(PlaceholderHash $placeholder, SetupCode $setup): int
    {
        $placeholder->value();

        $code = $setup->issueUnlessOneIsValid(Actor::cli('start'));
        $until = $code === null && $setup->isOpen() ? $setup->openUntil() : null;
        if ($until !== null) {
            // A code from an earlier start is still valid: kept, so a
            // redemption in progress goes on (task review M3).
            $note = 'First run: no operator yet. A setup code is valid until '.$until->toIso8601String().'; a new one with: artisan tesserarr:setup-code';
            Log::notice($note);
            $this->line($note);
        }
        if ($code !== null) {
            // The one place a secret is written to the log, on purpose: before
            // the first operator exists there is no other way to hand it over.
            Log::notice('First run: no operator yet. Setup code (valid '.SetupCode::VALID_HOURS.' hours, once): '.$code);
            $this->line('First run: no operator yet. Setup code (valid '.SetupCode::VALID_HOURS.' hours, once): '.$code);
        }

        return self::SUCCESS;
    }
}
