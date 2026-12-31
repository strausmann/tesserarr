<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Console\Commands\StartCommand;
use App\Runtime\RequiredQueue;
use Illuminate\Config\Repository;
use Symfony\Component\Process\Process;

it('takes the database of the application as the queue and nothing else', function (array $config, ?string $names) {
    $repository = new Repository(['database' => ['default' => 'pgsql'], 'queue' => ['default' => $config[0], 'connections' => ['database' => ['connection' => $config[1]]]]]);

    $problem = RequiredQueue::problem($repository);

    $names === null ? expect($problem)->toBeNull() : expect($problem)->toContain($names);
})->with([
    'the database' => [['database', null], null],
    'the database, named' => [['database', 'pgsql'], null],
    'redis' => [['redis', null], 'QUEUE_CONNECTION'],
    'sync' => [['sync', null], 'QUEUE_CONNECTION'],
    'another database' => [['database', 'other'], 'DB_QUEUE_CONNECTION'],
]);

it('does not start a worker of the central instance with another queue', function (string $queue, bool $stops) {
    $process = new Process([PHP_BINARY, 'artisan', 'queue:work', '--once', '--stop-when-empty', '--sleep=0'], base_path(), [
        'APP_ENV' => 'local',
        'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
        'QUEUE_CONNECTION' => $queue,
    ], null, 60);
    $process->run();
    $output = $process->getOutput().$process->getErrorOutput();

    if ($stops) {
        expect($process->getExitCode())->not->toBe(0)->and($output)->toContain('QUEUE_CONNECTION must be database');
    } else {
        expect($output)->not->toContain('QUEUE_CONNECTION must be database');
    }
})->with([
    'redis' => ['redis', true],
    'sync' => ['sync', true],
    'the database' => ['database', false],
]);

it('ends the migration with the same exit code, saying why, without a trace and before the database', function () {
    $process = new Process([PHP_BINARY, 'artisan', 'tesserarr:migrate'], base_path(), [
        'APP_ENV' => 'local',
        'DB_HOST' => 'nowhere.invalid',
        'QUEUE_CONNECTION' => 'redis',
    ], null, 30);
    $process->run();
    $output = $process->getOutput().$process->getErrorOutput();

    expect($process->getExitCode())->toBe(StartCommand::BAD_CONFIGURATION)
        ->and($output)->toContain('QUEUE_CONNECTION must be database')
        ->not->toContain('#0 ')->not->toContain('Exception')->not->toContain('.php:');
});

it('stops the start of the web process with the exit code the entrypoint ends on', function () {
    $process = new Process([PHP_BINARY, 'artisan', 'tesserarr:start'], base_path(), [
        'APP_ENV' => 'local',
        'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
        'QUEUE_CONNECTION' => 'redis',
    ], null, 60);
    $process->run();

    expect($process->getExitCode())->toBe(StartCommand::BAD_CONFIGURATION)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('QUEUE_CONNECTION must be database');
});

it('only checks the configuration when asked to, without the rest of the start', function () {
    $process = new Process([PHP_BINARY, 'artisan', 'tesserarr:start', '--check'], base_path(), [
        'APP_ENV' => 'local',
        'DB_HOST' => 'nowhere.invalid',
        'QUEUE_CONNECTION' => 'database',
    ], null, 30);
    $process->run();

    expect($process->getExitCode())->toBe(0);
});
