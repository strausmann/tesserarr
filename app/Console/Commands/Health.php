<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Runtime\InstanceRole;
use App\Support\SelfTest\SelfTest as Checks;
use Illuminate\Console\Command;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * The health check of a container (task 23): `ok` and exit 0, or `fail: <ids>`
 * and exit 1. Which checks count depends on the process the container runs
 * (`--role=web|worker|scheduler|reverb`, default web): a worker is healthy
 * when it loops, whatever the scheduler does. Changes nothing.
 */
final class Health extends Command
{
    protected $signature = 'tesserarr:health
        {--role=web : the process of this container: web, worker, scheduler or reverb}';

    protected $description = 'Health check for a container of the given role; prints ok or the failed checks, exit 0 only when healthy';

    public function handle(Checks $checks, InstanceRole $instance): int
    {
        $role = (string) $this->option('role');
        if (! isset(Checks::ROLE_CHECKS[$role])) {
            $this->error('Unknown role. Use one of: '.implode(', ', array_keys(Checks::ROLE_CHECKS)).'.');

            return SymfonyCommand::INVALID;
        }
        if ($instance !== InstanceRole::Central) {
            $this->error('The health command checks the central instance.');

            return SymfonyCommand::INVALID;
        }

        $failed = $checks->run(Checks::ROLE_CHECKS[$role])->failed();
        $this->line($failed === [] ? 'ok' : 'fail: '.implode(', ', $failed));

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
