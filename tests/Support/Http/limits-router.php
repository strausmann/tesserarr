<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| A service that misbehaves, for GuardedGetLimitsTest (php -S with this file as the router): an answer that never
| ends without saying how large it is, one that drips for ever, one that says it is too large, and a normal one.
*/

$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
set_time_limit(60);
ignore_user_abort(false);

if ($path === '/endless') {
    header('Content-Type: application/json');
    while (! connection_aborted()) {
        echo str_repeat('a', 8192);
        flush();
    }
    exit;
}

if ($path === '/drip') {
    header('Content-Type: application/json');
    while (! connection_aborted()) {
        echo 'a';
        flush();
        usleep(200_000);
    }
    exit;
}

if ($path === '/gzip') {
    // A few hundred bytes on the wire, 4 MiB once unpacked; sent whatever the client asked for.
    $body = (string) gzencode(str_repeat(' ', 4 * 1024 * 1024).'{"ok":true}', 9);
    header('Content-Type: application/json');
    header('Content-Encoding: gzip');
    header('Content-Length: '.strlen($body));
    echo $body;
    exit;
}

if ($path === '/echo-encoding') {
    header('Content-Type: application/json');
    echo json_encode(['accept_encoding' => $_SERVER['HTTP_ACCEPT_ENCODING'] ?? null]);
    exit;
}

if ($path === '/declared') {
    header('Content-Type: application/json');
    header('Content-Length: 5000000');
    echo '{';
    flush();
    sleep(2);
    exit;
}

header('Content-Type: application/json');
echo '{"ok":true}';
