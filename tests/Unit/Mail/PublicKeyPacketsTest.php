<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\InvalidRecipientKey;
use App\Mail\PublicKeyPackets;
use App\Mail\RecipientKey;
use OpenPGP\Common\Armor;
use OpenPGP\Enum\ArmorType;
use OpenPGP\Enum\Ecc;
use OpenPGP\Enum\KeyAlgorithm;
use OpenPGP\Enum\KeyType;
use OpenPGP\Enum\RSAKeySize;
use OpenPGP\OpenPGP;
use Tests\Support\Mail\CraftedKeys;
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

    expect(PublicKeyPackets::of($public)['packets'])->not->toBe('')
        ->and(refusedAs($public))->toBe($expected);
})->with([['normal', 'accepted'], ['sign-only', 'no_encryption_key'], ['expired', 'expired'], ['revoked', 'revoked']]);

function refusedWithin(string $armored, float $seconds): string
{
    $started = hrtime(true);
    $reason = refusedAs($armored);
    expect((hrtime(true) - $started) / 1e9)->toBeLessThan($seconds);

    return $reason;
}

/** A key of $algorithm with $count direct key signatures that fail at the public key operation. */
function signedKey(int $algorithm, string $material, int $count): string
{
    $body = CraftedKeys::body($algorithm, $material);
    $signatures = [];
    for ($i = 0; $i < $count; $i++) {
        $signatures[] = CraftedKeys::signature($body, 0x1F, salt: $i);
    }

    return CraftedKeys::armor(CraftedKeys::packet(6, $body), ...$signatures);
}

it('refuses parameters no real key has before any signature is checked', function (int $algorithm, string $material) {
    expect(refusedWithin(signedKey($algorithm, $material, 90), 0.5))->toBe('unsupported');
})->with([
    'rsa modulus over 8192 bits' => [CraftedKeys::RSA, CraftedKeys::rsa(16384)],
    'rsa exponent over 64 bits' => [CraftedKeys::RSA, CraftedKeys::rsa(3072, 3071)],
    'dsa prime over 3072 bits' => [CraftedKeys::DSA, CraftedKeys::dsa(4096, 256)],
    'dsa group order of 3000 bits' => [CraftedKeys::DSA, CraftedKeys::dsa(3072, 3000)],
    'elgamal prime over 8192 bits' => [CraftedKeys::ELGAMAL, CraftedKeys::elgamal(8200)],
    'an unknown curve' => [CraftedKeys::ECDSA, CraftedKeys::ec("\x2B\x81\x04\x00\x0A")],
    'an unknown algorithm' => [99, "\x00\x01\x01"],
]);

it('refuses a number that is not written in its shortest form', function () {
    $padded = pack('n', 2048)."\x00".str_repeat("\x81", 255).pack('n', 17)."\x01\x00\x01";

    expect(refusedAs(CraftedKeys::armor(CraftedKeys::packet(6, CraftedKeys::body(CraftedKeys::RSA, $padded)))))->toBe('unreadable');
});

it('refuses more signatures of its own than a real key has', function () {
    $material = CraftedKeys::rsa(8192);

    expect(refusedWithin(signedKey(CraftedKeys::RSA, $material, PublicKeyPackets::MAX_SIGNATURES + 1), 0.5))->toBe('too_large')
        // At the limit the library checks them all, with the largest key that passes: still quick.
        ->and(refusedWithin(signedKey(CraftedKeys::RSA, $material, PublicKeyPackets::MAX_SIGNATURES), 3.0))->not->toBe('too_large');
});

it('refuses more subkeys than a real key has', function () {
    $body = CraftedKeys::body(CraftedKeys::RSA, CraftedKeys::rsa(2048));
    $subkeys = str_repeat(CraftedKeys::packet(14, $body), PublicKeyPackets::MAX_KEYS);

    expect(refusedAs(CraftedKeys::armor(CraftedKeys::packet(6, $body), $subkeys)))->toBe('too_large');
});

/** The armored public key of $key with $extra packets behind it. */
function withPackets(string $armored, string ...$extra): string
{
    return armoredKey(Armor::decode($armored)->assert(ArmorType::PublicKey)->getData().implode('', $extra));
}

it('takes a key that others certified many times without checking their signatures', function () {
    [$public] = TestKeys::pair();
    $other = CraftedKeys::body(CraftedKeys::RSA, CraftedKeys::rsa(4096));
    $certifications = [];
    for ($i = 0; $i < 300; $i++) {
        $certifications[] = CraftedKeys::signature($other, 0x10, salt: $i);
    }
    // Behind the user id, where certifications of others stand.
    $packets = Armor::decode($public)->assert(ArmorType::PublicKey)->getData();

    expect(PublicKeyPackets::of(withPackets($public, ...$certifications))['packets'])->toBe($packets)
        ->and(refusedWithin(withPackets($public, ...$certifications), 2.0))->toBe('accepted');
});

it('reads a key whose signing and encryption subkeys are both revoked', function () {
    // Revoked subkeys are left out before the library reads the key, so it checks no revocation.
    $key = OpenPGP::generateKey(['Two <two@example.invalid>'], TestKeys::PASSPHRASE, KeyType::Ecc, curve: Ecc::Ed25519);
    $key = $key->addSubkey(TestKeys::PASSPHRASE, KeyAlgorithm::EdDsaLegacy, curve: Ecc::Ed25519, forSigning: true)->decrypt(TestKeys::PASSPHRASE);
    foreach ($key->getSubkeys() as $subkey) {
        $key = $key->revokeSubkey($subkey->getKeyID());
    }

    expect(refusedWithin($key->toPublic()->armor(), 2.0))->toBe('no_encryption_key');
});

it('takes the usual kinds of key', function (KeyType $type, ?Ecc $curve, ?RSAKeySize $size) {
    $key = OpenPGP::generateKey(['U <u@example.invalid>'], TestKeys::PASSPHRASE, $type, rsaKeySize: $size ?? RSAKeySize::Normal, curve: $curve ?? Ecc::Ed25519);

    expect(refusedWithin($key->toPublic()->armor(), 2.0))->toBe('accepted')
        ->and(RecipientKey::fingerprintOf($key->toPublic()->armor()))->toHaveLength(40);
})->with([
    'rsa 2048' => [KeyType::Rsa, null, RSAKeySize::Normal],
    'rsa 4096' => [KeyType::Rsa, null, RSAKeySize::UltraHigh],
    'ed25519 and curve25519' => [KeyType::Ecc, Ecc::Ed25519, null],
    'nist p-256' => [KeyType::Ecc, Ecc::Secp256r1, null],
    'brainpool 512' => [KeyType::Ecc, Ecc::BrainpoolP512r1, null],
]);
