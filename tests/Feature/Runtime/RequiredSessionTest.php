<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Console\Commands\StartCommand;
use App\Runtime\RequiredSession;
use Illuminate\Config\Repository;
use Symfony\Component\Process\Process;

it('takes the sessions table and nothing else', function (string $driver, string $environment, bool $allowed) {
    $problem = RequiredSession::problem(new Repository(['session' => ['driver' => $driver]]), $environment);

    $allowed ? expect($problem)->toBeNull() : expect($problem)->toContain('SESSION_DRIVER must be database');
})->with([
    ['database', 'production', true],
    ['array', 'local', true],
    ['array', 'testing', true],
    ['array', 'production', false],
    ['redis', 'production', false],
    ['redis', 'local', false],
    ['file', 'production', false],
    ['cookie', 'production', false],
]);

it('stops the start and the migration with another session store, saying why', function (string $command) {
    $process = new Process([PHP_BINARY, 'artisan', $command], base_path(), [
        'APP_ENV' => 'local',
        'DB_HOST' => 'nowhere.invalid',
        'SESSION_DRIVER' => 'redis',
        'QUEUE_CONNECTION' => 'database',
    ], null, 30);
    $process->run();

    expect($process->getExitCode())->toBe(StartCommand::BAD_CONFIGURATION)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('SESSION_DRIVER must be database');
})->with(['tesserarr:start', 'tesserarr:migrate']);
