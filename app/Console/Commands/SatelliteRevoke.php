<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Console\Support\TerminalText;
use App\Satellites\Satellite;
use App\Satellites\SatelliteRegistrar;
use Illuminate\Console\Command;

final class SatelliteRevoke extends Command
{
    protected $signature = 'tesserarr:satellite:revoke
        {name : the name of the satellite}';

    protected $description = 'Revoke a satellite: its token stops working at once; its media shares stay';

    public function handle(SatelliteRegistrar $registrar): int
    {
        $name = (string) $this->argument('name');
        $satellite = Satellite::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();

        if ($satellite === null) {
            $this->error(sprintf('No satellite named "%s".', TerminalText::safe($name)));

            return self::FAILURE;
        }

        if ($satellite->revoked_at !== null) {
            $this->info(sprintf('Satellite "%s" is revoked already.', TerminalText::safe($satellite->name)));

            return self::SUCCESS;
        }

        $registrar->revoke(Actor::console(), $satellite);
        $this->info(sprintf('Satellite "%s" revoked; its token no longer works.', TerminalText::safe($satellite->name)));

        return self::SUCCESS;
    }
}
