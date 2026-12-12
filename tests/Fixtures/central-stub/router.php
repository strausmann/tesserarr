<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| A stand-in for the central instance, for the process tests of the satellite
| role (tests/Support/CentralStub.php): `php -S 127.0.0.1:<port> router.php`.
| It answers the three satellite routes with fixed answers and appends one
| line per request to the file named by CENTRAL_STUB_LOG (method, path and
| whether a bearer token arrived; never the token itself).
*/

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

if (($log = getenv('CENTRAL_STUB_LOG')) !== false && $log !== '') {
    file_put_contents($log, json_encode(['method' => $method, 'path' => $path, 'bearer' => str_starts_with($header, 'Bearer tsr_')])."\n", FILE_APPEND | LOCK_EX);
}

if (! str_starts_with($header, 'Bearer tsr_')) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo '{"message":"Unauthenticated."}';

    return true;
}

if ($method === 'POST' && $path === '/api/v1/satellite/heartbeat') {
    http_response_code(204);

    return true;
}

if ($method === 'POST' && $path === '/api/v1/satellite/jobs/claim') {
    http_response_code(204);

    return true;
}

http_response_code(404);

return true;
