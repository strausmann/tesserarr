<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| No page of another origin may read an answer of the application: the web interface runs on the same origin, and
| the token API is for programs, not for pages. So no route allows cross-origin reading (config/cors.php).
*/

it('allows no other origin to read any answer', function (string $path) {
    $preflight = $this->call('OPTIONS', $path, server: [
        'HTTP_ORIGIN' => 'https://elsewhere.example.net',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
    ]);
    $plain = $this->get($path, ['Origin' => 'https://elsewhere.example.net']);

    foreach ([$preflight, $plain] as $response) {
        expect($response->headers->get('Access-Control-Allow-Origin'))->toBeNull()
            ->and($response->headers->get('Access-Control-Allow-Headers'))->toBeNull();
    }
})->with([
    'the token API' => '/api/v1/me',
    'the app API' => '/api/v1/app/me',
    'the version' => '/api/v1/app/version',
    'a page' => '/login',
]);
