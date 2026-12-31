<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\ConnectionAddress;
use App\Connections\InvalidConnectionAddress;

/*
| The address of a connection (task 19): the key of the connection is sent to
| it, so only a plain http or https address of one host is accepted, and the
| text that is stored is the one form it is used in.
*/

it('keeps one form of an address', function (string $given, string $stored) {
    expect(ConnectionAddress::parse($given))->toBe($stored);
})->with([
    'case and trailing slash' => ['HTTP://Sonarr.Example.invalid:8989/', 'http://sonarr.example.invalid:8989'],
    'a path of a reverse proxy' => ['https://media.example.invalid/sonarr/', 'https://media.example.invalid/sonarr'],
    'surrounding blanks' => ["  http://sonarr.example.invalid:8989 \n", 'http://sonarr.example.invalid:8989'],
    'an IPv6 address' => ['http://[2001:db8::1]:8989', 'http://[2001:db8::1]:8989'],
    'a documented port' => ['http://192.0.2.5:80', 'http://192.0.2.5:80'],
    'a container name with underscores (Syncthing, Plex)' => ['http://My_Sync_Thing:8384', 'http://my_sync_thing:8384'],
]);

it('refuses what the key must not be sent to', function (string $given, string $reason) {
    try {
        ConnectionAddress::parse($given);
        $this->fail('accepted '.$given);
    } catch (InvalidConnectionAddress $e) {
        expect($e->reason)->toBe($reason)
            // The refusal never repeats what was typed: it may hold a secret.
            ->and($e->getMessage())->not->toContain('SECRET');
    }
})->with([
    'another scheme' => ['ftp://x.example.invalid', 'scheme'],
    'file' => ['file:///etc/passwd', 'scheme'],
    'javascript' => ['javascript:alert(1)', 'scheme'],
    'no scheme' => ['sonarr.example.invalid:8989', 'scheme'],
    'user and password' => ['http://user:SECRET@x.example.invalid', 'userinfo'],
    'a user' => ['http://SECRET@x.example.invalid', 'userinfo'],
    'no host' => ['http:///path', 'host'],
    'a query' => ['http://x.example.invalid/?apikey=SECRET', 'query'],
    'a fragment' => ['http://x.example.invalid/#SECRET', 'query'],
    'a climb' => ['http://x.example.invalid/a/../b', 'path'],
    'a blank inside' => ['http://x.example.invalid/a b', 'format'],
    'a control character' => ["http://x.example.invalid/\x01", 'format'],
    'a backslash' => ['http://x.example.invalid\\@evil.example.invalid', 'format'],
    'port 0' => ['http://x.example.invalid:0', 'port'],
    'port too large' => ['http://x.example.invalid:70000', 'port'],
    'too long' => ['http://x.example.invalid/'.str_repeat('a', 2100), 'length'],
    'empty' => ['', 'scheme'],
]);

it('says whether two addresses lead to the same place', function () {
    expect(ConnectionAddress::sameOrigin('http://a.example.invalid:8989/x', 'HTTP://A.example.invalid:8989/y'))->toBeTrue()
        ->and(ConnectionAddress::sameOrigin('http://a.example.invalid:8989', 'https://a.example.invalid:8989'))->toBeFalse()
        ->and(ConnectionAddress::sameOrigin('http://a.example.invalid:8989', 'http://a.example.invalid:8990'))->toBeFalse()
        ->and(ConnectionAddress::sameOrigin('http://a.example.invalid', 'http://b.example.invalid'))->toBeFalse()
        // The default port of the scheme is the same place as no port.
        ->and(ConnectionAddress::sameOrigin('http://a.example.invalid', 'http://a.example.invalid:80'))->toBeTrue();
});
