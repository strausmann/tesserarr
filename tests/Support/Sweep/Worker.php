<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Sweep;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A real queue worker: `php artisan queue:work --once --tries=1` in a process
 * of its own, with the environment of the test (the database queue, the
 * mailer, the log channels of production). What it prints is captured for the
 * log search, since a container's output is a log too.
 */
final class Worker
{
    /**
     * Takes one job and runs it.
     *
     * @param  array<string, string>  $env  variables added to the environment of the test, for this worker only
     * @return array{exit: int, output: string}
     */
    public static function once(string $label, array $env = []): array
    {
        $process = new Process(
            [PHP_BINARY, base_path('artisan'), 'queue:work', 'database', '--once', '--tries=1', '--queue=default', '--no-interaction'],
            base_path(),
            $env === [] ? null : $env,
            null,
            90,
        );
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();
        LogSweeper::capture("worker output ({$label})", $output);

        if ($process->getExitCode() === null) {
            throw new RuntimeException("The queue worker ({$label}) did not finish.");
        }

        return ['exit' => (int) $process->getExitCode(), 'output' => $output];
    }
}
