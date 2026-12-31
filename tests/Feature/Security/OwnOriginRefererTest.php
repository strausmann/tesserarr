<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route as RouteFacade;

/*
| "Back" never leads to another origin, whatever the Referer says (OwnOriginReferer): a redirect built from it goes
| to the last own page of the session, else to "/".
*/

beforeEach(function () {
    RouteFacade::middleware('web')->post('_back', fn () => back());
    RouteFacade::middleware('web')->post('_invalid', fn (Request $request) => $request->validate(['name' => ['required']]));
});

/** `{host}` is the host of the instance in the test, `{own}` its host and port as APP_URL names them. */
function refererOf(string $referer): string
{
    $host = (string) parse_url(url('/'), PHP_URL_HOST);
    $port = parse_url(url('/'), PHP_URL_PORT);

    return str_replace(['{host}', '{own}'], [$host, $host.(is_int($port) ? ':'.$port : '')], $referer);
}

it('does not follow the Referer of another origin', function (string $referer, string $path) {
    $this->from('/settings/mail')->withHeader('Referer', refererOf($referer))
        ->post($path)->assertRedirect(url('/settings/mail'));
})->with([
    'another site' => 'https://mail.example.org/consent',
    'without a scheme' => '//evil.example/x',
    'the own host as a label of another' => 'https://{host}.evil.example/x',
    'the own host as the user part' => 'https://{host}@evil.example/x',
    'a user part before the own host' => 'https://evil.example@{own}/x',
    'a backslash' => 'https://evil.example\\@{own}/x',
    'another port' => 'http://{host}:8443/x',
    'no web address' => 'javascript:alert(1)',
    'a relative one' => 'evil.example/x',
])->with(['back()' => '/_back', 'a validation error' => '/_invalid']);

it('goes to the start page when the session knows none either', function () {
    $this->withHeader('Referer', 'https://mail.example.org/consent')->post('/_back')->assertRedirect(url('/'));
});

it('follows the Referer of the instance itself', function (string $referer) {
    $referer = refererOf($referer);

    $this->from('/settings/mail')->withHeader('Referer', $referer)->post('/_back')->assertRedirect($referer);
})->with([
    'the same scheme' => 'http://{own}/account?tab=security',
    'https in front of a proxy' => 'https://{own}/account',
]);
