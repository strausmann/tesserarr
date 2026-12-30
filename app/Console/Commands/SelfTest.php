<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Support\TerminalText;
use App\Runtime\InstanceRole;
use App\Support\SelfTest\CheckStatus;
use App\Support\SelfTest\SelfTest as Checks;
use Illuminate\Console\Command;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * The self-test of the central instance (task 23): database, migrations,
 * worker, scheduler, Reverb, storage, app key, relying-party id and the
 * sign-in timebox. Exit 0 unless a check failed; a warning is not a failure.
 * `--json` prints one object for scripts. Changes nothing.
 */
final class SelfTest extends Command
{
    protected $signature = 'tesserarr:selftest
        {--json : print the result as JSON}';

    protected $description = 'Check the instance (database, migrations, worker, scheduler, Reverb, storage, app key, stored secrets, personal data keys, passkey host, sign-in timebox); exit 0 unless one failed';

    public function handle(Checks $checks, InstanceRole $role): int
    {
        if ($role !== InstanceRole::Central) {
            $this->error('The self-test checks the central instance; a satellite reports through its container health.');

            return SymfonyCommand::INVALID;
        }

        $report = $checks->run();

        if ($this->option('json')) {
            $this->line((string) json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            foreach ($report->results as $result) {
                $this->line(sprintf('%-5s %-14s %s', strtoupper($result->status->value), $result->id, TerminalText::safe($result->message())));
            }
            $this->newLine();
            $this->line('Result: '.$report->status()->value);
        }

        return $report->status() === CheckStatus::Fail ? self::FAILURE : self::SUCCESS;
    }
}
