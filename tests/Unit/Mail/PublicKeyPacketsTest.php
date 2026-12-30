<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\InvalidRecipientKey;
use App\Mail\PublicKeyPackets;
use App\Mail\RecipientKey;
use OpenPGP\Common\Armor;
use OpenPGP\Enum\ArmorType;
use Tests\Support\Mail\TestKeys;

/*
| A key is judged by its packet headers before the OpenPGP library reads it
| (PublicKeyPackets): a small block must not cost much memory or time.
*/

/** A packet in the new header format with a five-octet length. */
function packet(int $tag, string $body): string
{
    return chr(0xC0 | $tag).chr(0xFF).pack('N', strlen($body)).$body;
}

function armoredKey(string $bytes): string
{
    return Armor::encode(ArmorType::PublicKey, $bytes);
}

function refusedAs(string $armored): string
{
    try {
        RecipientKey::fromArmored($armored);
    } catch (InvalidRecipientKey $invalid) {
        return $invalid->reason;
    }

    return 'accepted';
}

it('refuses a small key that holds a compressed packet without unpacking it', function () {
    // ZLIB (2): 32 MiB of zeros in about 32 KiB.
    $bomb = armoredKey(packet(8, "\x02".gzcompress(str_repeat("\0", 32 * 1024 * 1024), 9)));
    expect(strlen($bomb))->toBeLessThan(RecipientKey::MAX_BYTES);

    memory_reset_peak_usage();
    $before = memory_get_usage();
    $started = hrtime(true);

    expect(refusedAs($bomb))->toBe('unreadable')
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(4 * 1024 * 1024);
});

it('refuses packets that do not belong into a public key', function (string $bytes, string $reason) {
    expect(refusedAs(armoredKey($bytes)))->toBe($reason);
})->with([
    'literal data' => [packet(11, 'x'), 'unreadable'],
    'encrypted data' => [packet(18, 'x'), 'unreadable'],
    'secret key' => [packet(5, 'x'), 'private_key'],
    'secret subkey' => [packet(7, 'x'), 'private_key'],
    'partial length' => ["\xCD\xE0x", 'unreadable'],
    'indeterminate length' => ["\xB7x", 'unreadable'],
    'longer than the block' => ["\xCD\x10x", 'unreadable'],
    'no packet header' => ['abc', 'unreadable'],
    'nothing' => ['', 'unreadable'],
    'too many packets' => [str_repeat(packet(13, 'x'), PublicKeyPackets::MAX_PACKETS + 1), 'too_large'],
    'too large key material' => [packet(6, str_repeat('x', PublicKeyPackets::MAX_KEY_BYTES + 1)), 'too_large'],
]);

it('reads real keys, expired and revoked ones too', function (string $kind, string $expected) {
    [$public] = TestKeys::pair($kind);

    expect(PublicKeyPackets::of($public))->not->toBe('')
        ->and(refusedAs($public))->toBe($expected);
})->with([['normal', 'accepted'], ['sign-only', 'no_encryption_key'], ['expired', 'expired'], ['revoked', 'revoked']]);
