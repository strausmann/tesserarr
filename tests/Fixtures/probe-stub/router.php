<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| A stand-in for a Sonarr, Radarr, Prowlarr, Syncthing or Plex for the probe
| tests that need a real connection (tests/Support/Connections.php):
| `php -S 127.0.0.1:<port> router.php`. One line per request goes to the file
| named by CONNECTION_STUB_LOG: host, path and whether a key header arrived;
| never the key.
|
|   /redirect...      answers 302 to /captured on another name of this server
|   /captured         the place a redirect leads to
|   /hang             answers nothing for 30 seconds
*/

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$host = $_SERVER['HTTP_HOST'] ?? '';
$key = ($_SERVER['HTTP_X_API_KEY'] ?? '') !== '' || ($_SERVER['HTTP_X_PLEX_TOKEN'] ?? '') !== '';

if (($log = getenv('CONNECTION_STUB_LOG')) !== false && $log !== '') {
    file_put_contents($log, json_encode(['host' => $host, 'path' => $path, 'key' => $key])."\n", FILE_APPEND | LOCK_EX);
}

if (str_starts_with($path, '/redirect')) {
    $other = str_starts_with($host, 'localhost') ? str_replace('localhost', '127.0.0.1', $host) : str_replace('127.0.0.1', 'localhost', $host);
    header('Location: http://'.$other.'/captured', true, 302);

    return true;
}

if ($path === '/hang') {
    sleep(30);

    return true;
}

http_response_code(200);
header('Content-Type: application/json');
echo '{"version":"9.9.9"}';

return true;
