<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Other origins stay out of the pages: `Cross-Origin-Opener-Policy: same-origin` cuts the handle a page that opened
| one of ours holds, and `Cross-Origin-Resource-Policy: same-origin` keeps our answers from being loaded by pages of
| another origin. Every sign-in with a provider is a navigation of the whole window, and the windows the interface
| opens itself are opened with `noopener`, so none needs the handle.
*/

it('keeps every answer of the application to its own origin', function (string $path) {
    $response = $this->get($path);

    expect($response->headers->get('Cross-Origin-Resource-Policy'))->toBe('same-origin');
})->with(['a page' => '/login', 'a redirect' => '/', 'a 404' => '/no/such/page', 'an answer of the API' => '/api/v1/app/version']);

it('cuts the handle of an opener on a page', function (string $appUrl, string $url) {
    config(['app.url' => $appUrl]);

    $response = $this->get($url)->assertOk();

    expect($response->headers->get('Cross-Origin-Opener-Policy'))->toBe('same-origin');
})->with([
    'an https installation, also when a proxy hides it' => ['https://tesserarr.example.org', 'http://localhost/login'],
    'a request over https' => ['http://tesserarr.example.org', 'https://tesserarr.example.org/login'],
    'localhost' => ['http://localhost', 'http://localhost/login'],
]);

// A browser ignores the header on an origin it does not trust and says so as an error on every page.
it('sends no opener policy where the browser would ignore it', function () {
    config(['app.url' => 'http://tesserarr.example.org']);

    $response = $this->get('http://tesserarr.example.org/login')->assertOk();

    expect($response->headers->has('Cross-Origin-Opener-Policy'))->toBeFalse();
});

it('sends no opener policy with what is not a page', function () {
    config(['app.url' => 'https://tesserarr.example.org']);

    expect($this->get('/api/v1/app/version')->headers->has('Cross-Origin-Opener-Policy'))->toBeFalse();
});
