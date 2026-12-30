<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| An https server on a free port of 127.0.0.1 that answers the way a service
| must not be trusted to: a part of the path picks the answer.
| Run as a child process by tests/Feature/Connections/HostileAnswerTest.php:
|   php hostile_tls_server.php <certificate+key file>
| Prints "ready <port>" once it listens and serves until it is stopped (30 s at most).
|
|   /ok        a small JSON answer; the request headers are echoed in it
|   /gzip      a small compressed answer that unpacks to 32 MiB
|   /declared  says it is 64 MiB long
|   /endless   8 MiB without saying how long it is
*/

[, $pem] = $argv;
$context = stream_context_create(['ssl' => ['local_cert' => $pem]]);
$server = stream_socket_server('ssl://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "cannot listen: $error\n");
    exit(1);
}
$compressed = (string) gzencode(str_repeat("\0", 32 * 1024 * 1024), 9);
echo 'ready '.substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1)."\n";
fflush(STDOUT);

$deadline = time() + 30;
while (time() < $deadline) {
    $client = @stream_socket_accept($server, 1);
    if ($client === false) {
        continue;
    }
    $head = '';
    while (! str_contains($head, "\r\n\r\n") && ($chunk = fread($client, 8192)) !== false && $chunk !== '') {
        $head .= $chunk;
    }
    if ($head === '') {
        fclose($client);

        continue;
    }
    $target = explode(' ', explode("\r\n", $head)[0])[1] ?? '/';
    $segments = explode('/', strtok($target, '?'));
    $kind = array_values(array_intersect($segments, ['gzip', 'declared', 'endless']))[0] ?? 'ok';
    $type = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\n";

    if ($kind === 'gzip') {
        @fwrite($client, $type.'Content-Encoding: gzip'."\r\nContent-Length: ".strlen($compressed)."\r\n\r\n".$compressed);
    } elseif ($kind === 'declared') {
        @fwrite($client, $type.'Content-Length: '.(64 * 1024 * 1024)."\r\n\r\n{");
    } elseif ($kind === 'endless') {
        @fwrite($client, $type."\r\n");
        for ($i = 0; $i < 8 * 16; $i++) {
            if (@fwrite($client, str_repeat(' ', 65536)) === false) {
                break;
            }
        }
    } else {
        $body = (string) json_encode(['head' => $head]);
        @fwrite($client, $type.'Content-Length: '.strlen($body)."\r\n\r\n".$body);
    }
    @fclose($client);
}
