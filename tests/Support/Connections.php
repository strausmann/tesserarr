<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Helpers for the connection tests (task 19). Loaded by tests/Pest.php. Every
| address, key and version in the tests is made up: hosts end in
| `.example.invalid`, keys are marked so a leak can be searched for.
*/

use App\Connections\Connection;
use App\Connections\ConnectionKind;
use Symfony\Component\Process\Process;

/** A key the leak tests search for in every answer, log line and table. */
const CONNECTION_KEY_MARKER = 'fixture-marker-alpha';

/**
 * A stored connection. The slug and name follow the kind unless given.
 *
 * @param  array<string, mixed>  $overrides
 */
function connectionOf(ConnectionKind $kind = ConnectionKind::Sonarr, array $overrides = []): Connection
{
    static $n = 0;
    $n++;

    return Connection::query()->create([...[
        'kind' => $kind,
        'slug' => $kind->value.'-'.$n,
        'name' => ucfirst($kind->value).' '.$n,
        'base_url' => 'http://'.$kind->value.'-'.$n.'.example.invalid:8989',
        'api_key' => CONNECTION_KEY_MARKER,
        'api_key_set_at' => now()->subMinutes(10),
    ], ...$overrides]);
}

/**
 * The answer of the endpoint a probe reads, in the shape the service sends it.
 *
 * @return array<string, mixed>
 */
function versionBody(ConnectionKind $kind, string $version): array
{
    return match ($kind) {
        ConnectionKind::Plex => ['MediaContainer' => ['size' => 25, 'machineIdentifier' => 'synthetic-machine', 'version' => $version]],
        ConnectionKind::Syncthing => ['version' => $version, 'codename' => 'Synthetic', 'longVersion' => 'syncthing '.$version, 'os' => 'linux', 'arch' => 'amd64'],
        default => ['appName' => ucfirst($kind->value), 'version' => $version, 'instanceName' => 'Synthetic'],
    };
}

/**
 * A local server for the probes that need a real connection (a redirect, a
 * request that is never answered). It records every request in a file
 * (CONNECTION_STUB_LOG): host, path and whether a key header arrived, never
 * the key.
 *
 * @return array{url: string, alias_url: string, log: string}
 */
function startProbeStub(): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $log = tempnam(sys_get_temp_dir(), 'probe-stub-');
    $process = new Process(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__).'/Fixtures/probe-stub/router.php'],
        env: ['CONNECTION_STUB_LOG' => (string) $log, 'PHP_CLI_SERVER_WORKERS' => '2'],
    );
    $process->start();
    register_shutdown_function(static function () use ($process, $log): void {
        $process->stop(1);
        @unlink((string) $log);
    });

    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if ($probe !== false) {
            fclose($probe);

            return ['url' => "http://127.0.0.1:{$port}", 'alias_url' => "http://localhost:{$port}", 'log' => (string) $log];
        }
        usleep(50_000);
    }

    $process->stop(1);
    throw new RuntimeException('the probe stub did not start: '.$process->getErrorOutput());
}

/**
 * The requests the probe stub saw.
 *
 * @return list<array{host: string, path: string, key: bool}>
 */
function probeStubRequests(string $log): array
{
    $lines = array_filter(explode("\n", (string) file_get_contents($log)));

    return array_values(array_map(fn (string $line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines));
}
