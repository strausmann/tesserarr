<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\InvalidRecipientKey;
use App\Mail\KeyCheck;
use App\Mail\KeyFacts;
use App\Mail\PgpMimeEncrypter;
use App\Mail\PublicKeyPackets;
use App\Mail\RecipientKey;
use OpenPGP\Common\Armor;
use OpenPGP\Enum\ArmorType;
use OpenPGP\Enum\Ecc;
use OpenPGP\Enum\KeyAlgorithm;
use OpenPGP\Enum\KeyType;
use OpenPGP\Enum\RSAKeySize;
use OpenPGP\OpenPGP;
use Symfony\Component\Mime\Email;
use Tests\Support\Mail\CraftedKeys;
use Tests\Support\Mail\TestKeys;

/*
| A key block must not cost much memory or time: its shape is checked from the
| packet headers (PublicKeyPackets), and the OpenPGP library reads it in a
| process with limits (KeyCheck).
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
    'too many packets' => [packet(6, 'x').str_repeat(packet(13, 'x'), PublicKeyPackets::MAX_PACKETS), 'too_large'],
    'a user id before the key' => [packet(13, 'x'), 'unreadable'],
    'two keys' => [packet(6, 'x').packet(6, 'x'), 'multiple_keys'],
]);

it('reads real keys, expired and revoked ones too', function (string $kind, string $expected) {
    [$public] = TestKeys::pair($kind);

    expect(refusedAs($public))->toBe($expected);
})->with([['normal', 'accepted'], ['sign-only', 'no_encryption_key'], ['expired', 'expired'], ['revoked', 'revoked']]);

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

/** The answer for $armored, which has to come within the limits of the check. */
function answeredInTime(string $armored): string
{
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $started = hrtime(true);
    $reason = refusedAs($armored);
    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(KeyCheck::SECONDS + 2.0)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(16 * 1024 * 1024);

    return $reason;
}

it('ends the check of a key that would take the library too long', function () {
    // RSA with an exponent as long as its modulus: each of the signatures is slow to check.
    app()->instance(KeyCheck::class, new KeyCheck(1.0));
    $started = hrtime(true);

    expect(refusedAs(signedKey(CraftedKeys::RSA, CraftedKeys::rsa(3072, 3071), 250)))->toBe('too_costly')
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(3.0);
});

it('answers in time for keys built to be expensive', function (int $algorithm, string $material, int $count) {
    // Not refused for its length: the library was asked.
    expect(answeredInTime(signedKey($algorithm, $material, $count)))->not->toBe('too_large');
})->with([
    'many signatures' => [CraftedKeys::RSA, CraftedKeys::rsa(8192), 250],
    'rsa 16384' => [CraftedKeys::RSA, CraftedKeys::rsa(16384), 199],
    'ed448 with many signatures' => [28, str_repeat("\x5A", 57), 250],
    'dsa with a group order of 3000 bits' => [CraftedKeys::DSA, CraftedKeys::dsa(3072, 3000), 199],
]);

it('refuses a key the library cannot read without running out of memory', function () {
    // Signing and encryption subkey both revoked: the library calls itself until the memory is gone.
    $key = OpenPGP::generateKey(['Two <two@example.invalid>'], TestKeys::PASSPHRASE, KeyType::Ecc, curve: Ecc::Ed25519);
    $key = $key->addSubkey(TestKeys::PASSPHRASE, KeyAlgorithm::EdDsaLegacy, curve: Ecc::Ed25519, forSigning: true)->decrypt(TestKeys::PASSPHRASE);
    foreach ($key->getSubkeys() as $subkey) {
        $key = $key->revokeSubkey($subkey->getKeyID());
    }

    expect(answeredInTime($key->toPublic()->armor()))->not->toBe('accepted');
});

it('refuses a key the library judges as usable but cannot encrypt to', function () {
    // A valid encryption subkey beside a revoked signing subkey and a revoked user id: judging passes, the
    // encryption asks for the preferences of the user id and the library calls itself without end.
    $key = OpenPGP::generateKey(['Loop <loop@example.invalid>'], TestKeys::PASSPHRASE, KeyType::Ecc, curve: Ecc::Ed25519);
    $key = $key->addSubkey(TestKeys::PASSPHRASE, KeyAlgorithm::EdDsaLegacy, curve: Ecc::Ed25519, forSigning: true)->decrypt(TestKeys::PASSPHRASE);
    foreach ($key->getSubkeys() as $subkey) {
        if ($subkey->isSigningKey()) {
            $key = $key->revokeSubkey($subkey->getKeyID());
        }
    }
    $armored = $key->revokeUser('Loop <loop@example.invalid>')->toPublic()->armor();

    expect(KeyFacts::judge($armored)->reason)->toBeNull()
        ->and(answeredInTime($armored))->not->toBe('accepted');
});

it('sends nothing and goes on when the encryption does not end', function () {
    $script = (string) tempnam(sys_get_temp_dir(), 'key-check-');
    file_put_contents($script, '<?php $all = []; while (true) { $all[] = str_repeat("x", 1 << 20); }');
    [$public] = TestKeys::pair();
    $email = (new Email)->text('the link');

    try {
        expect(fn () => (new PgpMimeEncrypter(new KeyCheck(10.0, $script)))->seal($email, $public))->toThrow(InvalidRecipientKey::class);
        expect($email->getTextBody())->toBe('the link');
    } finally {
        unlink($script);
    }
});

it('ends a check by its time and by its memory', function (string $code, float $seconds) {
    $script = (string) tempnam(sys_get_temp_dir(), 'key-check-');
    file_put_contents($script, "<?php {$code}");
    $started = hrtime(true);

    try {
        (new KeyCheck($seconds, $script))->facts('unused');
        $reason = 'answered';
    } catch (InvalidRecipientKey $invalid) {
        $reason = $invalid->reason;
    } finally {
        unlink($script);
    }

    expect($reason)->toBe('too_costly')->and((hrtime(true) - $started) / 1e9)->toBeLessThan($seconds + 2.0);
})->with([
    'never ends' => ['sleep(30);', 0.5],
    'takes all the memory' => ['$all = []; while (true) { $all[] = str_repeat("x", 1 << 20); }', 10.0],
    'says nothing' => ['exit(0);', 5.0],
]);

/** The armored public key of $key with $extra packets behind it. */
function withPackets(string $armored, string ...$extra): string
{
    return armoredKey(Armor::decode($armored)->assert(ArmorType::PublicKey)->getData().implode('', $extra));
}

it('takes a key that others certified many times', function () {
    [$public] = TestKeys::pair();
    $other = CraftedKeys::body(CraftedKeys::RSA, CraftedKeys::rsa(4096));
    $certifications = [];
    for ($i = 0; $i < 300; $i++) {
        $certifications[] = CraftedKeys::signature($other, 0x10, salt: $i);
    }

    expect(answeredInTime(withPackets($public, ...$certifications)))->toBe('accepted');
});

it('does not take an expired key for valid when its only user id is revoked', function () {
    $key = OpenPGP::generateKey(['Old <old@example.invalid>'], TestKeys::PASSPHRASE, KeyType::Ecc, curve: Ecc::Ed25519, keyExpiry: 86400, time: new DateTimeImmutable('-3 days'));
    $key = $key->decrypt(TestKeys::PASSPHRASE)->revokeUser('Old <old@example.invalid>');

    expect(refusedAs($key->toPublic()->armor()))->not->toBe('accepted');
});

it('takes the usual kinds of key and notes what a page shows of them', function (KeyType $type, ?Ecc $curve, ?RSAKeySize $size) {
    $key = OpenPGP::generateKey(['U <u@example.invalid>'], TestKeys::PASSPHRASE, $type, rsaKeySize: $size ?? RSAKeySize::Normal, curve: $curve ?? Ecc::Ed25519);
    $armored = $key->toPublic()->armor();

    expect(answeredInTime($armored))->toBe('accepted')
        ->and(RecipientKey::factsOf($armored)?->fingerprint)->toHaveLength(40)
        ->and(RecipientKey::factsOf($armored)?->state())->toBe('usable');
})->with([
    'rsa 2048' => [KeyType::Rsa, null, RSAKeySize::Normal],
    'rsa 4096' => [KeyType::Rsa, null, RSAKeySize::UltraHigh],
    'ed25519 and curve25519' => [KeyType::Ecc, Ecc::Ed25519, null],
    'nist p-256' => [KeyType::Ecc, Ecc::Secp256r1, null],
    'brainpool 512' => [KeyType::Ecc, Ecc::BrainpoolP512r1, null],
]);
