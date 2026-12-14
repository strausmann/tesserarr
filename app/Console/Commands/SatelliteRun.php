<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Runtime\InstanceRole;
use App\Satellites\Agent\Agent;
use App\Satellites\Agent\AgentSettings;
use App\Satellites\Agent\CentralClient;
use App\Satellites\Agent\HealthFile;
use App\Satellites\Agent\JobRunner;
use App\Satellites\Agent\SatelliteMisconfigured;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;

/**
 * The process of the satellite role: dials out to the central instance and
 * does what it is given (App\Satellites\Agent\Agent). No database, no queue,
 * no session, no open port.
 */
final class SatelliteRun extends Command
{
    protected $signature = 'tesserarr:satellite:run
        {--once : send one heartbeat, fetch one job, then exit (0 when the central instance answered both)}';

    protected $description = 'Run the satellite: heartbeat, fetch jobs, send results (needs TESSERARR_ROLE=satellite)';

    public function handle(InstanceRole $role, Factory $http, LoggerInterface $log): int
    {
        if ($role !== InstanceRole::Satellite) {
            $this->error('This command runs the satellite role: set TESSERARR_ROLE=satellite.');

            return self::FAILURE;
        }

        try {
            $settings = AgentSettings::fromConfig((array) config('tesserarr.satellite'));
        } catch (SatelliteMisconfigured $misconfigured) {
            $this->error($misconfigured->getMessage());

            return self::FAILURE;
        }

        $version = (string) config('app.version');
        $central = new CentralClient($http, $settings, $version);
        $agent = new Agent(
            $central,
            new JobRunner($settings->roots, $version, $central, syncthingKey: $settings->syncthingKey, syncthingUrl: $settings->syncthingUrl),
            $settings->roots,
            new HealthFile($settings->healthFile),
            $log,
            $version,
        );

        // A stop signal ends the loop after its current step, and the health
        // file goes with the process.
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, static fn () => $agent->stop());
            }
        }

        return $agent->run((bool) $this->option('once'));
    }
}
