<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Strausmann\JmapClient\Auth\AuthorizationCodeFlow;
use Strausmann\JmapClient\Auth\AuthorizationServer;
use Strausmann\JmapClient\Auth\DeviceAuthorization;
use Strausmann\JmapClient\Auth\DeviceFlow;
use Strausmann\JmapClient\Auth\TokenEndpoint;
use Strausmann\JmapClient\Discovery\HostGuard;
use Strausmann\JmapClient\Exceptions\OAuthFailed;
use Strausmann\JmapClient\Tests\FakeDns;
use Strausmann\JmapClient\Tests\Support;
use Strausmann\JmapClient\Url;

/*
| URLs a mail or authorization server hands over (endpoints, the pages of a
| device sign-in) are called, stored and shown as links. Only absolute https
| URLs with a host pass; `javascript:`, `data:`, `http:` and relative URLs
| are refused at every entry point.
*/

dataset('unsafe urls', [
    'javascript' => 'javascript:alert(1)',
    'javascript, mixed case' => 'JavaScript:alert(1)',
    'data' => 'data:text/html,<script>alert(1)</script>',
    'http' => 'http://mail.example.org/device',
    'relative' => '/device',
    'scheme-relative' => '//mail.example.org/device',
    'no host' => 'https:///device',
    'user info' => 'https://user:pw@mail.example.org/device',
    'whitespace' => 'https://mail.example.org/de vice',
    'leading space' => ' https://mail.example.org/device',
]);

it('accepts an absolute https url with a host', function () {
    expect(Url::isHttps('https://mail.example.org/device?user_code=WDJB-MJHT'))->toBeTrue()
        ->and(Url::isHttps('HTTPS://mail.example.org:8443/'))->toBeTrue();
});

it('refuses every other url', function (string $url) {
    expect(Url::isHttps($url))->toBeFalse();
})->with('unsafe urls');

it('refuses metadata with an endpoint that is not https', function (string $key, string $url) {
    $json = Support::json('authorization-server.json');
    $json[$key] = $url;

    expect(fn () => AuthorizationServer::fromArray($json))->toThrow(OAuthFailed::class, 'invalid_metadata');
})->with(['issuer', 'token_endpoint', 'authorization_endpoint', 'device_authorization_endpoint', 'registration_endpoint', 'revocation_endpoint'])
    ->with('unsafe urls');

it('refuses a device sign-in whose pages are not https', function (string $field, string $url) {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $answer = Support::json('device-authorization.json');
    $answer[$field] = $url;
    $http = Support::http(['https://mail.example.org/auth/device' => Factory::response($answer)]);
    $flow = new DeviceFlow(new TokenEndpoint($http, new HostGuard(new FakeDns(['mail.example.org' => ['93.184.216.20']]))));

    expect(fn () => $flow->start(AuthorizationServer::fromArray(Support::json('authorization-server.json')), 'c'))
        ->toThrow(OAuthFailed::class, 'invalid_device_response');

    $stored = (new DeviceAuthorization('d', 'ABCD', 'https://mail.example.org/device', null, 5, CarbonImmutable::now()->addMinute(), CarbonImmutable::now()))->toArray();
    $stored[$field] = $url;
    expect(fn () => DeviceAuthorization::fromArray($stored))->toThrow(OAuthFailed::class, 'invalid_device_response');
    CarbonImmutable::setTestNow();
})->with(['verification_uri', 'verification_uri_complete'])->with(['javascript:alert(1)', 'data:text/html,x', 'http://mail.example.org/device', '/device']);

it('accepts a device sign-in with https pages', function () {
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    $http = Support::http(['https://mail.example.org/auth/device' => Factory::response(Support::fixture('device-authorization.json'))]);
    $flow = new DeviceFlow(new TokenEndpoint($http, new HostGuard(new FakeDns(['mail.example.org' => ['93.184.216.20']]))));

    $device = $flow->start(AuthorizationServer::fromArray(Support::json('authorization-server.json')), 'c');
    expect(DeviceAuthorization::fromArray($device->toArray())->verificationUri)->toBe('https://mail.example.org/device');
    CarbonImmutable::setTestNow();
});

it('never builds a sign-in url on an authorization endpoint that is not https', function () {
    $server = new AuthorizationServer('https://mail.example.org', 'https://mail.example.org/auth/token', 'javascript:alert(1)');

    expect(fn () => (new AuthorizationCodeFlow(new TokenEndpoint(new Factory)))->begin($server, 'c', 'https://tesserarr.example.org/cb'))
        ->toThrow(OAuthFailed::class, 'invalid_metadata');
});
