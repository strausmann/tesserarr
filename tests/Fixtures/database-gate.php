<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// A TCP gate in front of the real PostgreSQL, for tests of the waiting: it
// plays what a client meets while the server container starts or restarts and
// then forwards to the server.
//
//   php database-gate.php <listen port> <server host> <server port> <phases>
//
// <phases> is a comma separated list of `name:milliseconds`, the last one may
// be `forward`: refuse (nothing listens), starting (the server's own "the
// database system is starting up"), drop (accepted and closed), mute (forwarded,
// but the query of the probe never reaches the server), forward.
// Prints "ready" when the clock starts.

[, $port, $host, $serverPort, $script] = $argv;

$phases = array_map(static function (string $phase): array {
    [$name, $milliseconds] = array_pad(explode(':', $phase), 2, null);

    return [$name, $milliseconds === null ? null : (int) $milliseconds / 1000];
}, explode(',', $script));

$listener = null;
$pairs = [];
$started = microtime(true);
fwrite(STDOUT, "ready\n");

while (true) {
    $elapsed = microtime(true) - $started;
    $current = 'forward';
    foreach ($phases as [$name, $seconds]) {
        if ($seconds === null || $elapsed < $seconds) {
            $current = $name;
            break;
        }
        $elapsed -= $seconds;
    }

    if ($current === 'refuse') {
        if ($listener !== null) {
            fclose($listener);
            $listener = null;
        }
    } elseif ($listener === null) {
        $listener = stream_socket_server("tcp://127.0.0.1:{$port}");
        if ($listener === false) {
            exit(1);
        }
    }

    $read = $listener === null ? [] : [$listener];
    foreach ($pairs as [$client, $server]) {
        $read[] = $client;
        $read[] = $server;
    }
    if ($read === []) {
        usleep(20_000);

        continue;
    }
    $write = $except = null;
    if (stream_select($read, $write, $except, 0, 20_000) < 1) {
        continue;
    }

    foreach ($read as $stream) {
        if ($stream === $listener) {
            $client = stream_socket_accept($listener, 1);
            if ($client === false) {
                continue;
            }
            if ($current === 'forward' || $current === 'mute') {
                $pairs[] = [$client, stream_socket_client("tcp://{$host}:{$serverPort}"), $current === 'mute'];

                continue;
            }
            if ($current === 'starting') {
                fread($client, 8192);
                $fields = "SFATAL\0VFATAL\0C57P03\0Mthe database system is starting up\0\0";
                fwrite($client, 'E'.pack('N', strlen($fields) + 4).$fields);
            }
            fclose($client);

            continue;
        }
        foreach ($pairs as $key => [$client, $server, $mute]) {
            if ($stream !== $client && $stream !== $server) {
                continue;
            }
            $data = fread($stream, 65536);
            if ($data === '' || $data === false) {
                fclose($client);
                fclose($server);
                unset($pairs[$key]);

                continue;
            }
            if ($mute && $stream === $client && str_contains($data, 'select 1')) {
                continue;
            }
            fwrite($stream === $client ? $server : $client, $data);
        }
    }
}
