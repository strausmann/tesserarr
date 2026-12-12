<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Symfony\Component\Process\Process;

/*
| A stand-in for the central instance (tests/Fixtures/central-stub/router.php)
| for the process tests of the satellite role: a PHP built-in server on a free
| loopback port, stopped when the run ends.
*/

/**
 * @return array{url: string, log: string, process: Process}
 */
function startCentralStub(): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $log = tempnam(sys_get_temp_dir(), 'central-stub-');
    $process = new Process(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__).'/Fixtures/central-stub/router.php'],
        env: ['CENTRAL_STUB_LOG' => $log, 'PHP_CLI_SERVER_WORKERS' => '1'],
    );
    $process->start();
    register_shutdown_function(static function () use ($process, $log): void {
        $process->stop(1);
        @unlink($log);
    });

    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if ($probe !== false) {
            fclose($probe);

            return ['url' => "http://127.0.0.1:{$port}", 'log' => $log, 'process' => $process];
        }
        usleep(50_000);
    }

    $process->stop(1);
    throw new RuntimeException('the central stub did not start: '.$process->getErrorOutput());
}
