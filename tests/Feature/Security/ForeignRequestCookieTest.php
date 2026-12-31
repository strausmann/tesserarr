<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// A page of another site sends no session cookie with its form (SameSite=Lax). An answer that set a fresh one
// would replace the reader's: signed out, or a held invitation gone. Such a request gets no cookie and no session.

/** @return list<string> */
function cookieNames(mixed $response): array
{
    return array_values(array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies()));
}

it('sets no cookie for a request of another site that carries no session', function (string $method, string $uri, array $headers) {
    $response = $this->call($method, $uri, server: $this->transformHeadersToServerVars($headers));

    expect($response->getStatusCode())->toBe(419)
        ->and(cookieNames($response))->toBe([]);
})->with([
    'a form that signs out' => ['POST', '/logout', ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'navigate']],
    'a form at the sign-in' => ['POST', '/login', ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'navigate']],
    'the session API' => ['POST', '/api/v1/app/invitations', ['Sec-Fetch-Site' => 'cross-site']],
    'an image' => ['GET', '/login', ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'no-cors']],
    'a browser without fetch metadata, by its Origin' => ['POST', '/logout', ['Origin' => 'https://elsewhere.example']],
    'an opaque origin' => ['POST', '/logout', ['Origin' => 'null']],
]);

it('lets a link from another site in and starts its session', function (string $method) {
    $response = $this->call($method, '/login', server: $this->transformHeadersToServerVars([
        'Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'navigate',
    ]));

    $response->assertOk();
    expect(cookieNames($response))->toContain(config('session.cookie'), 'XSRF-TOKEN');
})->with(['GET', 'HEAD']);

it('treats a request of this origin as before', function (array $headers) {
    if (($headers['Origin'] ?? null) === 'own') {
        // The scheme, host and port the test request goes to (APP_URL, which differs between environments).
        $url = parse_url(url('/login'));
        $headers['Origin'] = $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
    }
    $response = $this->call('POST', '/login', server: $this->transformHeadersToServerVars($headers));

    expect($response->getStatusCode())->not->toBe(419)
        ->and(cookieNames($response))->toContain(config('session.cookie'));
})->with([
    'fetch metadata' => [['Sec-Fetch-Site' => 'same-origin']],
    'its own Origin' => [['Origin' => 'own']],
    'no header at all' => [[]],
]);

it('leaves a request of another site alone when it carries the session', function () {
    $response = $this->withCookie(config('session.cookie'), str_repeat('a', 40))
        ->call('POST', '/logout', server: $this->transformHeadersToServerVars(['Sec-Fetch-Site' => 'cross-site']), cookies: [config('session.cookie') => 'x']);

    // The CSRF check decides (it is off in this run); this guard does not answer for it.
    expect($response->getStatusCode())->not->toBe(419);
});
