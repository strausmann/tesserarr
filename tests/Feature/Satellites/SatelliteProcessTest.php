<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Symfony\Component\Process\Process;

/*
| The satellite role as a real process with the defaults of a production
| container (task 18): nothing of the test environment leaks in, the settings a
| satellite must ignore are set against it, and the only database it could
| reach does not exist. Its Laravel runs in a child process (`php artisan`), the
| central instance is a stub (tests/Fixtures/central-stub).
*/

/** The environment of a satellite container, plus what the test adds. */
function satelliteEnv(array $extra = []): array
{
    return [
        // What phpunit.xml sets for the tests must not reach the child.
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'CACHE_STORE' => 'database',
        'SESSION_DRIVER' => 'database',
        'QUEUE_CONNECTION' => 'database',
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '1',
        'TESSERARR_ROLE' => 'satellite',
        'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
        ...$extra,
    ];
}

it('starts with the production defaults of a satellite: array cache, array session, sync queue', function () {
    $process = new Process([PHP_BINARY, 'artisan', 'about', '--json'], base_path(), satelliteEnv());
    $process->mustRun();

    $about = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($about['drivers']['cache'])->toBe('array')
        ->and($about['drivers']['queue'])->toBe('sync')
        ->and($about['drivers']['session'])->toBe('array');
});

it('refuses `satellite:run` on a central instance', function () {
    $process = new Process([PHP_BINARY, 'artisan', 'tesserarr:satellite:run', '--once'], base_path(), satelliteEnv(['TESSERARR_ROLE' => 'central']));
    $process->run();

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('TESSERARR_ROLE=satellite');
});

it('says what is missing and repeats no value when it is misconfigured', function () {
    $process = new Process([PHP_BINARY, 'artisan', 'tesserarr:satellite:run', '--once'], base_path(), satelliteEnv([
        'TESSERARR_CENTRAL_URL' => 'http://central.example.org',
        'TESSERARR_SATELLITE_TOKEN' => 'tsr_secret-in-the-environment',
    ]));
    $process->run();
    $output = $process->getOutput().$process->getErrorOutput();

    expect($process->getExitCode())->toBe(1)
        ->and($output)->toContain('TESSERARR_CENTRAL_URL')
        ->and($output)->not->toContain('tsr_secret-in-the-environment');
});

it('sends one heartbeat and one claim to the central instance with its token, touching no database', function () {
    $stub = startCentralStub();
    @unlink('/tmp/tesserarr-satellite-ok');
    $tokenFile = tempnam(sys_get_temp_dir(), 't18-token');
    file_put_contents($tokenFile, "tsr_process-test-token\n");

    $process = new Process([PHP_BINARY, 'artisan', 'tesserarr:satellite:run', '--once'], base_path(), satelliteEnv([
        'TESSERARR_CENTRAL_URL' => $stub['url'],
        'TESSERARR_SATELLITE_TOKEN_FILE' => $tokenFile,
        'TESSERARR_SATELLITE_ROOTS' => 'tv=/srv/tv',
    ]));
    $process->setTimeout(60);
    $process->run();
    unlink($tokenFile);

    $requests = array_map(fn (string $line) => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($stub['log']))));

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and($requests)->toBe([
            ['method' => 'POST', 'path' => '/api/v1/satellite/heartbeat', 'bearer' => true],
            ['method' => 'POST', 'path' => '/api/v1/satellite/jobs/claim', 'bearer' => true],
        ])
        // The health file the container HEALTHCHECK reads.
        ->and(file_exists('/tmp/tesserarr-satellite-ok'))->toBeTrue();

    @unlink('/tmp/tesserarr-satellite-ok');
});

it('exits 1 and leaves no health file when the central instance refuses its token', function () {
    $stub = startCentralStub();
    @unlink('/tmp/tesserarr-satellite-ok');

    $process = new Process([PHP_BINARY, 'artisan', 'tesserarr:satellite:run', '--once'], base_path(), satelliteEnv([
        'TESSERARR_CENTRAL_URL' => $stub['url'],
        // No "tsr_" prefix: the stub answers 401.
        'TESSERARR_SATELLITE_TOKEN' => 'wrong-token',
    ]));
    $process->setTimeout(60);
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and(file_exists('/tmp/tesserarr-satellite-ok'))->toBeFalse();
});
