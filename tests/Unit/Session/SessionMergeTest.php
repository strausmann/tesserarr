<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Session\SessionMerge;

/*
| The rules of the merge a session save does (ADR-0043): base is what the request loaded, mine what it holds, theirs
| what is stored by now.
*/

it('writes the whole sign-in state of a request that changed any part of it', function (array $change) {
    $base = ['login_web_a' => 1, 'auth' => ['sign_in_epoch' => 5], 'mfa' => ['context' => ['user' => 1]], 'login' => ['id' => 1]];
    $mine = array_replace_recursive($base, $change);
    $theirs = ['login_web_a' => 2, 'auth' => ['sign_in_epoch' => 7], 'mfa' => ['context' => ['user' => 2]], 'password_hash_web' => 'theirs'];

    expect(SessionMerge::merge($base, $mine, $theirs))->toEqualCanonicalizing($mine);
})->with([
    'the account' => [['login_web_a' => 3]],
    'the epoch' => [['auth' => ['sign_in_epoch' => 6]]],
    'the confirmed password' => [['auth' => ['password_confirmed_at' => 9]]],
    'the second factor' => [['mfa' => ['context' => ['second_factor_at' => 9]]]],
    'the pending sign-in' => [['login' => ['remember' => true]]],
]);

it('writes none of the sign-in state of a request that changed none of it', function () {
    $base = ['login_web_a' => 1, 'auth' => ['sign_in_epoch' => 5], 'mfa' => ['context' => ['user' => 1]], 'note' => 'a'];
    $theirs = ['login_web_a' => 2, 'auth' => ['sign_in_epoch' => 7], 'mfa' => ['context' => ['user' => 2]], 'note' => 'a'];

    expect(SessionMerge::merge($base, ['note' => 'b'] + $base, $theirs))->toEqual(['note' => 'b'] + $theirs);
});

it('merges the named maps entry by entry, and an entry as one value', function () {
    $base = ['confirmation' => ['proofs' => ['one' => ['n' => 1, 'mac' => 'a']]], 'mfa' => ['totp_setup' => 'x']];
    $mine = ['confirmation' => ['proofs' => ['one' => ['n' => 2, 'mac' => 'b'], 'two' => ['n' => 3]]], 'mfa' => ['totp_setup' => 'x']];
    $theirs = ['confirmation' => ['proofs' => ['one' => ['n' => 4, 'mac' => 'c'], 'three' => ['n' => 5]], 'flows' => ['one' => ['n' => 6]]], 'mfa' => ['totp_setup' => 'x', 'upstream_bootstrap' => 'y']];

    expect(SessionMerge::merge($base, $mine, $theirs))->toEqual([
        'confirmation' => ['proofs' => ['one' => ['n' => 2, 'mac' => 'b'], 'three' => ['n' => 5], 'two' => ['n' => 3]], 'flows' => ['one' => ['n' => 6]]],
        'mfa' => ['totp_setup' => 'x', 'upstream_bootstrap' => 'y'],
    ]);
});

it('lets a removal win over an unchanged value and lose against a new one', function () {
    $base = ['invitation' => ['reservations' => [1 => 'old', 2 => 'old']]];
    $mine = [];
    $theirs = ['invitation' => ['reservations' => [1 => 'old', 2 => 'new']]];

    expect(SessionMerge::merge($base, $mine, $theirs))->toBe(['invitation' => ['reservations' => [2 => 'new']]])
        // The other way round: what this request set anew stays although the other removed it.
        ->and(SessionMerge::merge($base, $theirs, $mine))->toBe(['invitation' => ['reservations' => [2 => 'new']]]);
});

it('keeps a flashed value another request set while this one aged its own', function () {
    $base = ['_flash' => ['old' => [], 'new' => ['mine']], 'mine' => 1];
    $aged = ['_flash' => ['old' => ['mine'], 'new' => []], 'mine' => 1];
    $theirs = ['_flash' => ['old' => [], 'new' => ['mine', 'status']], 'mine' => 1, 'status' => 'saved'];

    $merged = SessionMerge::merge($base, $aged, $theirs);

    expect($merged['_flash']['new'])->toBe(['status'])
        ->and($merged['_flash']['old'])->toBe(['mine'])
        ->and($merged['status'])->toBe('saved');
});

// The text of the message is the one from before: only the stamp of the flash tells that it was set again.
it('keeps a message set again with the same text, whichever request saves first', function () {
    $base = ['_flash' => ['old' => ['status'], 'new' => [], 'stamp' => ['status' => 'one']], 'status' => 'saved'];
    $again = ['_flash' => ['old' => ['status'], 'new' => [], 'stamp' => ['status' => 'two']], 'status' => 'saved'];
    $aged = ['_flash' => ['old' => [], 'new' => []]];

    // The request that set it again saves first, then the one that aged it; and the other way round.
    $againFirst = SessionMerge::merge($base, $aged, $again);
    $agedFirst = SessionMerge::merge($base, $again, $aged);

    foreach ([$againFirst, $agedFirst] as $merged) {
        expect($merged['status'])->toBe('saved')
            ->and($merged['_flash']['old'])->toBe(['status'])
            ->and($merged['_flash']['stamp'])->toBe(['status' => 'two']);
    }
});

it('lets a request that only aged a message remove it', function () {
    $base = ['_flash' => ['old' => ['status'], 'new' => [], 'stamp' => ['status' => 'one']], 'status' => 'saved', 'a' => 1];

    $merged = SessionMerge::merge($base, ['_flash' => ['old' => [], 'new' => []], 'a' => 1], [...$base, 'a' => 2]);

    expect($merged)->not->toHaveKey('status')
        ->and($merged['_flash'])->not->toHaveKey('stamp')
        ->and($merged['_flash']['old'])->toBe([]);
});

it('compares content, not the order of the keys', function () {
    expect(SessionMerge::same(['a' => 1, 'b' => [2]], ['b' => [2], 'a' => 1]))->toBeTrue()
        ->and(SessionMerge::same(['a' => 1], ['a' => '1']))->toBeFalse();
});
