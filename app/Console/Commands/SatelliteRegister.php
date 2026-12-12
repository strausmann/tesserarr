<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Console\Support\TerminalText;
use App\Satellites\SatelliteRegistrar;
use App\Satellites\SatelliteRequestRefused;
use Illuminate\Console\Command;

final class SatelliteRegister extends Command
{
    protected $signature = 'tesserarr:satellite:register
        {name : what to call the satellite, e.g. the machine it runs on (1 to 80 characters)}';

    protected $description = 'Register a satellite and print its token once';

    public function handle(SatelliteRegistrar $registrar): int
    {
        try {
            $issued = $registrar->register(Actor::console(), (string) $this->argument('name'));
        } catch (SatelliteRequestRefused $refused) {
            $this->error(match ($refused->reason) {
                SatelliteRequestRefused::NAME => 'Give the satellite a name of 1 to 80 characters, without control characters.',
                SatelliteRequestRefused::NAME_TAKEN => 'A satellite with that name exists already.',
                default => 'Refused.',
            });

            return self::FAILURE;
        }

        $this->info(sprintf('Satellite %d "%s" registered.', $issued->satellite->id, TerminalText::safe($issued->satellite->name)));
        $this->line('Copy the token now, into a Docker secret; Tesserarr keeps only its hash and cannot show it again:');
        // Alone on its line, so a script can take it.
        $this->line($issued->plainTextToken);

        return self::SUCCESS;
    }
}
