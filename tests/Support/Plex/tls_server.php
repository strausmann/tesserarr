<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| A tiny https server standing in for plex.tv on a free port of 127.0.0.1 (task 14, the
| transport test): run as a child process by tests/Feature/Identity/
| PlexTransportTest.php so the request goes through the real Guzzle and
| libcurl stack, a real TLS handshake included. Usage:
|   php tls_server.php <certificate+key file> <request log file> <requests to serve>
| Prints "ready <port>" once it listens. Every answer is synthetic.
*/

[, $pem, $log, $count] = $argv;
$context = stream_context_create(['ssl' => ['local_cert' => $pem, 'allow_self_signed' => true, 'verify_peer' => false]]);
$server = stream_socket_server('ssl://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "cannot listen: $error\n");
    exit(1);
}
echo 'ready '.substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1)."\n";
fflush(STDOUT);

$served = 0;
$deadline = time() + 30;
while ($served < (int) $count && time() < $deadline) {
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
    [$requestLine] = explode("\r\n", $head);
    [$method, $target] = explode(' ', $requestLine);
    file_put_contents($log, json_encode(['request' => $requestLine, 'head' => $head])."\n", FILE_APPEND);
    $path = (string) parse_url($target, PHP_URL_PATH);

    if ($method === 'POST' && $path === '/api/v2/pins') {
        $status = '201 Created';
        $body = json_encode(['id' => 5150, 'code' => 'transportcode', 'expiresIn' => 1800, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800), 'authToken' => null]);
    } elseif ($method === 'GET' && $path === '/api/v2/pins/5150') {
        $status = '200 OK';
        $body = json_encode(['id' => 5150, 'code' => 'transportcode', 'authToken' => 'synthetic-transport-token']);
    } elseif ($method === 'GET' && $path === '/api/v2/user' && str_contains($head, 'X-Plex-Token: synthetic-transport-token')) {
        $status = '200 OK';
        $body = json_encode(['id' => 31337, 'username' => 'transport', 'title' => 'Transport']);
    } else {
        $status = '404 Not Found';
        $body = '{}';
    }
    fwrite($client, "HTTP/1.1 $status\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n$body");
    fclose($client);
    $served++;
}
