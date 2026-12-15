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
use App\MediaShares\MediaShare;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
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

    // The identifier of a Plex server is written by a test of the connection only, never mass-assigned.
    $machineIdentifier = $overrides['machine_identifier'] ?? null;
    unset($overrides['machine_identifier']);

    $connection = Connection::query()->create([...[
        'kind' => $kind,
        'slug' => $kind->value.'-'.$n,
        'name' => ucfirst($kind->value).' '.$n,
        'base_url' => 'http://'.$kind->value.'-'.$n.'.example.invalid:8989',
        'api_key' => CONNECTION_KEY_MARKER,
        'api_key_set_at' => now()->subMinutes(10),
    ], ...$overrides]);

    if ($machineIdentifier !== null) {
        $connection->forceFill(['machine_identifier' => $machineIdentifier])->save();
    }

    return $connection;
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

/** A Plex server identifier as Plex writes one: 40 hexadecimal characters, made up and told apart by $n. */
function plexMachineId(int $n = 1): string
{
    return substr(sha1('machine-fixture-'.$n), 0, 40);
}

/**
 * What a Plex server answers at `GET /` with a token, with an identifier.
 *
 * @return array<string, mixed>
 */
function plexRootBody(string $version = '1.41.2.9200', mixed $machineIdentifier = null): array
{
    return ['MediaContainer' => ['size' => 25, 'machineIdentifier' => $machineIdentifier ?? plexMachineId(), 'version' => $version]];
}

/**
 * Adds the two columns that tie a share to the Plex library it was made from (task 22b), when this checkout does not
 * have them yet. Task 22b owns them (the migration, the foreign key, the CHECK); this only lets the tests of the
 * link of task 22c run next to it, and does nothing once the columns are there. The change is undone with the
 * test's transaction.
 */
function ensurePlexBindingColumns(): void
{
    if (Schema::hasColumn('media_shares', 'plex_connection_id')) {
        return;
    }
    Schema::table('media_shares', function (Blueprint $table) {
        $table->foreignId('plex_connection_id')->nullable()->constrained('connections')->nullOnDelete();
        $table->string('plex_section_key', 20)->nullable();
    });
}

/**
 * A share the way the import of task 22b makes it: tied to the Plex connection and the key of the library.
 */
function shareFromLibrary(?Connection $plex, string $sectionKey, string $name = 'Movies'): MediaShare
{
    ensurePlexBindingColumns();
    $share = indexedShare(['Movies/Alpha'], $name);
    $share->forceFill(['plex_connection_id' => $plex?->id, 'plex_section_key' => $sectionKey])->save();

    return $share->refresh();
}
