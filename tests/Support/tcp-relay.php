<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// php tcp-relay.php <listen port> <host> <port>: passes TCP connections on to the database, so a test can take the
// database away from one process (kill: connections are refused) or make it hang (SIGSTOP: the kernel still takes
// connections and data, nothing answers) without touching the server the other tests use.

[, $listen, $host, $port] = $argv;

$server = stream_socket_server("tcp://127.0.0.1:{$listen}");
if ($server === false) {
    exit(1);
}

/** @var array<int, array{resource, int}> $peers each end with the id of the other */
$peers = [];
while (true) {
    $read = [$server, ...array_column($peers, 0)];
    $write = $except = null;
    if (@stream_select($read, $write, $except, null) === false) {
        continue;
    }
    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = stream_socket_accept($server);
            $database = stream_socket_client("tcp://{$host}:{$port}");
            if ($client !== false && $database !== false) {
                $peers[(int) $client] = [$client, (int) $database];
                $peers[(int) $database] = [$database, (int) $client];
            }

            continue;
        }
        if (! isset($peers[(int) $stream])) {
            continue;
        }
        $other = $peers[$peers[(int) $stream][1]][0];
        $bytes = fread($stream, 65536);
        if ($bytes === false || $bytes === '') {
            unset($peers[(int) $stream], $peers[(int) $other]);
            fclose($stream);
            fclose($other);

            continue;
        }
        fwrite($other, $bytes);
    }
}
