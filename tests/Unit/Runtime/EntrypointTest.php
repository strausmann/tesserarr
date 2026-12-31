<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Runtime\InstanceRole;
use App\Runtime\ProcessRole;
use Symfony\Component\Process\Process;

function runEntrypoint(array $arguments, ?string $role): Process
{
    $process = new Process(
        ['sh', dirname(__DIR__, 3).'/docker/entrypoint.sh', ...$arguments],
        env: ['TESSERARR_ROLE' => $role ?? false],
    );
    $process->run();

    return $process;
}

it('refuses every process role on an instance of the other role', function (ProcessRole $process) {
    $wrong = $process->instanceRole() === InstanceRole::Central ? InstanceRole::Satellite : InstanceRole::Central;

    $result = runEntrypoint([$process->value], $wrong->value);

    expect($result->getExitCode())->toBe(64)
        ->and($result->getErrorOutput())->toContain("process role '{$process->value}' needs TESSERARR_ROLE={$process->instanceRole()->value}");
})->with(ProcessRole::cases());

it('treats an unset TESSERARR_ROLE as central', function () {
    $result = runEntrypoint([ProcessRole::Satellite->value], null);

    expect($result->getExitCode())->toBe(64)
        ->and($result->getErrorOutput())->toContain('needs TESSERARR_ROLE=satellite');
});

it('rejects an unknown command with exit code 64', function () {
    $result = runEntrypoint(['hub'], 'central');

    expect($result->getExitCode())->toBe(64)
        ->and($result->getErrorOutput())->toContain("unknown command 'hub'");
});

it('starts the Reverb server on all interfaces at the port the web server forwards to', function (?string $port, string $expected) {
    // A stand-in for php that writes what it was asked to run. The role "reverb" replaces the shell with it (exec),
    // so the container stops with the server and passes SIGTERM on to it.
    $bin = sys_get_temp_dir().'/tesserarr-entrypoint-'.bin2hex(random_bytes(4));
    mkdir($bin);
    $log = $bin.'/log';
    file_put_contents($bin.'/php', "#!/bin/sh\necho \"\$*\" >> \"\$T_LOG\"\n");
    chmod($bin.'/php', 0755);

    $env = ['TESSERARR_ROLE' => 'central', 'PATH' => $bin.':'.getenv('PATH'), 'T_LOG' => $log, 'REVERB_SERVER_PORT' => $port ?? false];
    $process = new Process(['sh', dirname(__DIR__, 3).'/docker/entrypoint.sh', 'reverb'], env: $env);
    $process->run();
    $logged = is_file($log) ? trim((string) file_get_contents($log)) : '';
    @unlink($bin.'/php');
    @unlink($log);
    @rmdir($bin);

    expect($process->getExitCode())->toBe(0)
        ->and($logged)->toBe($expected);
})->with([
    'the default' => [null, '/app/artisan reverb:start --host=0.0.0.0 --port=8081'],
    'from the environment' => ['9000', '/app/artisan reverb:start --host=0.0.0.0 --port=9000'],
]);

it('does not serve when the start reports a configuration the instance does not run with', function (int $status, int $expected, string $ran) {
    $bin = sys_get_temp_dir().'/tesserarr-entrypoint-'.bin2hex(random_bytes(4));
    mkdir($bin);
    $log = $bin.'/log';
    file_put_contents($bin.'/php', "#!/bin/sh\nexit $status\n");
    file_put_contents($bin.'/frankenphp', "#!/bin/sh\necho served >> \"\$T_LOG\"\n");
    chmod($bin.'/php', 0755);
    chmod($bin.'/frankenphp', 0755);

    $process = new Process(['sh', dirname(__DIR__, 3).'/docker/entrypoint.sh', 'web'], env: ['TESSERARR_ROLE' => 'central', 'PATH' => $bin.':'.getenv('PATH'), 'T_LOG' => $log]);
    $process->run();
    $logged = is_file($log) ? trim((string) file_get_contents($log)) : '';
    @unlink($bin.'/php');
    @unlink($bin.'/frankenphp');
    @unlink($log);
    @rmdir($bin);

    expect($process->getExitCode())->toBe($expected)->and($logged)->toBe($ran);
})->with([
    'another queue' => [78, 78, ''],
    'any other failure of the start' => [1, 0, 'served'],
]);

it('checks the configuration before the worker, the scheduler and the default command of the image', function (array $command, int $status, bool $starts) {
    $bin = sys_get_temp_dir().'/tesserarr-entrypoint-'.bin2hex(random_bytes(4));
    mkdir($bin);
    $log = $bin.'/log';
    file_put_contents($bin.'/php', "#!/bin/sh\ncase \"\$*\" in *--check) exit $status;; esac\necho worker >> \"\$T_LOG\"\nexec sleep 30\n");
    file_put_contents($bin.'/frankenphp', "#!/bin/sh\necho served >> \"\$T_LOG\"\n");
    chmod($bin.'/php', 0755);
    chmod($bin.'/frankenphp', 0755);

    $process = new Process(['sh', dirname(__DIR__, 3).'/docker/entrypoint.sh', ...$command], env: ['TESSERARR_ROLE' => 'central', 'PATH' => $bin.':'.getenv('PATH'), 'T_LOG' => $log]);
    $process->setTimeout(30);
    $process->start();
    // The worker role keeps its two workers alive: wait for the first thing that starts, then stop it.
    for ($i = 0; $i < 50 && $process->isRunning() && ! is_file($log); $i++) {
        usleep(100_000);
        clearstatcache();
    }
    $process->stop(5, SIGTERM);
    clearstatcache();
    $started = is_file($log);
    @unlink($bin.'/php');
    @unlink($bin.'/frankenphp');
    @unlink($log);
    @rmdir($bin);

    expect($started)->toBe($starts);
    if (! $starts) {
        expect($process->getExitCode())->toBe(78);
    }
})->with([
    'worker, another queue' => [['worker'], 78, false],
    'worker' => [['worker'], 0, true],
    'scheduler, another queue' => [['scheduler'], 78, false],
    'scheduler' => [['scheduler'], 0, true],
    'default command, another queue' => [['frankenphp', 'run'], 78, false],
    'default command' => [['frankenphp', 'run'], 0, true],
    'default command, any other failure of the check' => [['frankenphp', 'run'], 1, true],
]);
