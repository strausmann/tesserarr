<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\KeyFacts;
use App\Mail\KeyWork;
use OpenPGP\OpenPGP;
use Tests\Support\Mail\TestKeys;

/*
| What the process of KeyCheck does, run here in the test process with keys
| that are known to end: what it says of a key and what it encrypts.
*/

it('judges a key and encrypts the message to it', function () {
    [$public, $private] = TestKeys::pair();

    ['facts' => $facts, 'sealed' => $sealed] = KeyWork::run($public, 'the link');

    expect($facts['reason'])->toBeNull()
        ->and($facts['fingerprint'])->toHaveLength(40)
        ->and($facts['encryption_key_id'])->not->toBeNull()
        ->and(OpenPGP::decryptMessage((string) $sealed, [$private])->getLiteralData()->getData())->toBe('the link');
});

it('encrypts nothing to a key that may not be used', function (string $kind, string $reason) {
    [$public] = TestKeys::pair($kind);

    ['facts' => $facts, 'sealed' => $sealed] = KeyWork::run($public, 'the link');

    expect($sealed)->toBeNull()
        ->and($facts['reason'])->toBe($reason)
        ->and($facts['fingerprint'])->toHaveLength(40);
})->with([['expired', 'expired'], ['revoked', 'revoked'], ['sign-only', 'no_encryption_key']]);

it('names a block it cannot read', function () {
    expect(KeyWork::run('not a key', 'x')['facts']['reason'])->toBe('unreadable');
});

it('says from what it noted whether the key still encrypts', function () {
    expect((new KeyFacts(null, 'AB', null))->state())->toBe('usable')
        ->and((new KeyFacts(null, 'AB', now()->addDay()->getTimestamp()))->state())->toBe('usable')
        ->and((new KeyFacts(null, 'AB', now()->subDay()->getTimestamp()))->state())->toBe('expired')
        ->and((new KeyFacts('revoked'))->state())->toBe('revoked')
        ->and(KeyFacts::fromArray('nothing'))->toBeNull();
});
