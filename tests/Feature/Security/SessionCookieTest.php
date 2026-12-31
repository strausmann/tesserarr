<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Support\SelfTest\Checks\HttpsCheck;
use Illuminate\Support\Facades\Artisan;

/*
| The cookies of the session follow the scheme of APP_URL, not the one a request arrived with: behind a proxy that
| TESSERARR_TRUSTED_PROXIES does not name, every request looks like plain http. With https the cookie is Secure and
| named with `__Host-` (only this host, only https, the whole site). An installation served over plain http stays
| as it is.
*/

/**
 * config/session.php as it reads with these environment variables.
 *
 * @param  array<string, string>  $environment
 * @return array<string, mixed>
 */
function sessionConfigWith(array $environment): array
{
    $names = ['APP_URL', 'APP_NAME', 'SESSION_SECURE_COOKIE', 'SESSION_COOKIE', 'SESSION_DOMAIN', 'SESSION_PATH'];
    $before = [];
    foreach ($names as $name) {
        $before[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null];
        unset($_SERVER[$name], $_ENV[$name]);
    }
    foreach (['APP_NAME' => 'Tesserarr', ...$environment] as $name => $value) {
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    try {
        return require config_path('session.php');
    } finally {
        foreach ($before as $name => [$server, $env]) {
            unset($_SERVER[$name], $_ENV[$name]);
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
        }
    }
}

it('derives Secure and the name of the session cookie from APP_URL', function (array $environment, ?bool $secure, string $cookie) {
    $config = sessionConfigWith($environment);

    expect($config['secure'])->toBe($secure)->and($config['cookie'])->toBe($cookie);
})->with([
    'https' => [['APP_URL' => 'https://tesserarr.example.org'], true, '__Host-tesserarr-session'],
    'https in capitals' => [['APP_URL' => 'HTTPS://tesserarr.example.org'], true, '__Host-tesserarr-session'],
    'plain http' => [['APP_URL' => 'http://192.0.2.10:8080'], null, 'tesserarr-session'],
    'no APP_URL' => [[], null, 'tesserarr-session'],
    'https, an empty override' => [['APP_URL' => 'https://tesserarr.example.org', 'SESSION_SECURE_COOKIE' => ''], true, '__Host-tesserarr-session'],
    'https, Secure switched off' => [['APP_URL' => 'https://tesserarr.example.org', 'SESSION_SECURE_COOKIE' => 'false'], false, 'tesserarr-session'],
    'http, Secure switched on' => [['APP_URL' => 'http://tesserarr.example.org', 'SESSION_SECURE_COOKIE' => 'true'], true, 'tesserarr-session'],
    'https with a cookie domain' => [['APP_URL' => 'https://tesserarr.example.org', 'SESSION_DOMAIN' => 'example.org'], true, 'tesserarr-session'],
    'https with a cookie path' => [['APP_URL' => 'https://tesserarr.example.org', 'SESSION_PATH' => '/t'], true, 'tesserarr-session'],
    'a name of the operator' => [['APP_URL' => 'https://tesserarr.example.org', 'SESSION_COOKIE' => 'own'], true, 'own'],
]);

it('sends both cookies Secure over a request that looks like plain http, when APP_URL is https', function () {
    $config = sessionConfigWith(['APP_URL' => 'https://tesserarr.example.org']);
    config(['session.secure' => $config['secure'], 'session.cookie' => $config['cookie']]);

    $response = $this->get('http://localhost/login')->assertOk();
    $cookies = collect($response->headers->getCookies())->keyBy->getName();

    expect($cookies->get('__Host-tesserarr-session'))->not->toBeNull()
        ->and($cookies->get('__Host-tesserarr-session')->isSecure())->toBeTrue()
        ->and($cookies->get('__Host-tesserarr-session')->getDomain())->toBeNull()
        ->and($cookies->get('__Host-tesserarr-session')->getPath())->toBe('/')
        // The interface reads this one by its name; Secure keeps it off plain http.
        ->and($cookies->get('XSRF-TOKEN')->isSecure())->toBeTrue();
});

/** @return array<string, mixed> */
function httpsCheck(): array
{
    Artisan::call('tesserarr:selftest', ['--json' => true]);

    return collect(json_decode(Artisan::output(), true)['checks'])->firstWhere('id', 'https');
}

it('warns when APP_URL is https and a request for that host arrives as http', function () {
    config(['app.url' => 'https://tesserarr.example.org']);
    expect(httpsCheck())->toMatchArray(['status' => 'ok']);

    // A health probe or another name says nothing about the way visitors come.
    $this->get('http://localhost/up');
    $this->get('http://localhost/login');
    expect(httpsCheck())->toMatchArray(['status' => 'ok']);

    $this->get('http://tesserarr.example.org/login');
    expect(httpsCheck())->toMatchArray(['status' => 'warn', 'code' => 'insecure_request'])
        ->and(app(HttpsCheck::class)->run()->status->value)->toBe('warn');
});

it('does not warn when the request arrives as https, or APP_URL is plain http', function (string $appUrl, string $url) {
    config(['app.url' => $appUrl]);

    $this->get($url);

    expect(httpsCheck())->toMatchArray(['status' => 'ok']);
})->with([
    'https all the way' => ['https://tesserarr.example.org', 'https://tesserarr.example.org/login'],
    'a plain http installation' => ['http://tesserarr.example.org', 'http://tesserarr.example.org/login'],
]);
