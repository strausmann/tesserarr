<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\ConnectionAddress;
use App\Connections\ExternalAddress;
use App\Connections\InvalidConnectionAddress;
use App\Connections\InvalidExternalAddress;

/*
| The external address of a connection (task 22c) is the target of a link, never of a request. It is held to
| narrower rules than the address Tesserarr asks where a link is dangerous (scheme, user name, backslash,
| fragment), and to wider ones where it is useful (a query).
*/

function refusedBecause(string $given): string
{
    try {
        ExternalAddress::parse($given);
    } catch (InvalidExternalAddress $e) {
        // The refusal never repeats what was typed: it may hold a password.
        expect($e->getMessage())->not->toContain('SECRET');

        return $e->reason;
    }

    return 'accepted';
}

it('accepts an https address and stores the cleaned form', function () {
    expect(ExternalAddress::parse('https://sonarr.example.net'))->toBe('https://sonarr.example.net')
        ->and(ExternalAddress::parse('  http://192.0.2.5:8989/sonarr  '))->toBe('http://192.0.2.5:8989/sonarr')
        ->and(ExternalAddress::parse('https://[2001:db8::1]:8443'))->toBe('https://[2001:db8::1]:8443');
});

it('refuses javascript:, ftp: and data: addresses', function (string $given) {
    expect(refusedBecause($given))->toBe('scheme');
})->with([
    'javascript' => 'javascript:alert(1)',
    'javascript with slashes' => 'javascript://example.net/%0Aalert(1)',
    'ftp' => 'ftp://files.example.net',
    'data' => 'data:text/html;base64,PHNjcmlwdD4=',
    'no scheme' => 'sonarr.example.net',
    'empty' => '',
]);

it('refuses an address with a user name or password', function (string $given) {
    expect(refusedBecause($given))->toBe('userinfo');
})->with([
    'user and password' => 'https://user:SECRET@sonarr.example.net',
    'a user' => 'https://SECRET@sonarr.example.net',
    'user before a path' => 'https://SECRET@sonarr.example.net/a',
    'user before a query' => 'https://SECRET@sonarr.example.net?a=b',
]);

it('refuses a backslash that a browser reads as a slash', function () {
    expect(refusedBecause('https://gut.example\\@boese.example'))->toBe('format')
        ->and(refusedBecause('https://gut.example\\path'))->toBe('format');
});

it('refuses an address longer than 2048 characters or with whitespace or control characters', function (string $given, string $reason) {
    expect(refusedBecause($given))->toBe($reason);
})->with([
    'too long' => ['https://sonarr.example.net/'.str_repeat('a', 2100), 'length'],
    'a blank inside' => ['https://sonarr.example.net/a b', 'format'],
    'a tab inside' => ["https://sonarr.example.net/a\tb", 'format'],
    'a line break inside' => ["https://sonarr.example.net/a\nb", 'format'],
    'a control character' => ["https://sonarr.example.net/\x01", 'format'],
    'a delete character' => ["https://sonarr.example.net/\x7F", 'format'],
]);

it('refuses a fragment', function (string $given) {
    expect(refusedBecause($given))->toBe('fragment');
})->with([
    'a fragment' => 'https://sonarr.example.net/#SECRET',
    'a fragment after a query' => 'https://sonarr.example.net/?a=b#x',
    'a bare hash' => 'https://sonarr.example.net#',
]);

it('refuses a host, a port or a path no link may carry', function (string $given, string $reason) {
    expect(refusedBecause($given))->toBe($reason);
})->with([
    'no host' => ['https:///path', 'host'],
    'port 0' => ['https://sonarr.example.net:0', 'port'],
    'port too large' => ['https://sonarr.example.net:70000', 'port'],
    'a climb' => ['https://sonarr.example.net/a/../b', 'path'],
    'a dot segment' => ['https://sonarr.example.net/./b', 'path'],
]);

it('accepts an address with a path and a query and keeps them', function () {
    expect(ExternalAddress::parse('https://sonarr.example.net/app/series?view=grid&sort=title%20asc'))->toBe('https://sonarr.example.net/app/series?view=grid&sort=title%20asc')
        ->and(ExternalAddress::parse("https://sonarr.example.net/app?q=a+b,c;d=e:f@g/h?i!j'k(l)m*n$-o_p.q~r"))->toBe("https://sonarr.example.net/app?q=a+b,c;d=e:f@g/h?i!j'k(l)m*n$-o_p.q~r");
});

it('refuses a query character a link has no use for', function (string $given) {
    expect(refusedBecause($given))->toBe('query');
})->with([
    'a quote' => 'https://sonarr.example.net/?a="b',
    'an angle bracket' => 'https://sonarr.example.net/?a=<b',
    'a backtick' => 'https://sonarr.example.net/?a=`b',
    'a pipe' => 'https://sonarr.example.net/?a=b|c',
    'a brace' => 'https://sonarr.example.net/?a={b}',
    'a caret' => 'https://sonarr.example.net/?a=^b',
    'a non-ASCII letter' => 'https://sonarr.example.net/?a=ä',
]);

it('stores the cleaned form: lowercase scheme and host, a bare trailing slash removed', function () {
    expect(ExternalAddress::parse('HTTPS://Sonarr.Example.NET/'))->toBe('https://sonarr.example.net')
        ->and(ExternalAddress::parse('HTTP://Sonarr.Example.NET:8989'))->toBe('http://sonarr.example.net:8989')
        // Only a bare slash goes: the slash of a path stays, as typed.
        ->and(ExternalAddress::parse('https://sonarr.example.net/app/'))->toBe('https://sonarr.example.net/app/');
});

it('keeps https://h.example/?a=b exactly as typed', function () {
    expect(ExternalAddress::parse('https://h.example/?a=b'))->toBe('https://h.example/?a=b')
        ->and(ExternalAddress::parse('https://h.example/app/?a=b'))->toBe('https://h.example/app/?a=b')
        // The case of a path and a query is part of it.
        ->and(ExternalAddress::parse('https://H.example/App?Q=B'))->toBe('https://h.example/App?Q=B');
});

it('does not read an at sign after a question mark as credentials', function () {
    expect(ExternalAddress::parse('https://host.example?mail=a@b'))->toBe('https://host.example?mail=a@b')
        ->and(ExternalAddress::parse('https://host.example/p?mail=a@b'))->toBe('https://host.example/p?mail=a@b')
        // The same rule is in the shared helper, so the address Tesserarr asks is refused for the query, not for credentials.
        ->and(fn () => ConnectionAddress::parse('https://host.example?mail=a@b'))->toThrow(fn (InvalidConnectionAddress $e) => $e->reason === 'query');
});

it('leaves the behaviour of ConnectionAddress unchanged after the shared helper', function (string $given, ?string $stored) {
    if ($stored === null) {
        expect(fn () => ConnectionAddress::parse($given))->toThrow(InvalidConnectionAddress::class);

        return;
    }
    expect(ConnectionAddress::parse($given))->toBe($stored);
})->with([
    'case and trailing slash' => ['HTTP://Sonarr.Example.invalid:8989/', 'http://sonarr.example.invalid:8989'],
    'a path with trailing slashes' => ['https://media.example.invalid/sonarr//', 'https://media.example.invalid/sonarr'],
    'a query is still refused' => ['https://media.example.invalid/?a=b', null],
    'a fragment is still refused' => ['https://media.example.invalid/#a', null],
    'credentials are still refused' => ['https://u:p@media.example.invalid', null],
    'a backslash is still refused' => ['https://media.example.invalid\\@evil.example.invalid', null],
    'javascript is still refused' => ['javascript:alert(1)', null],
]);
