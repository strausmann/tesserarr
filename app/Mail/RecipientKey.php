<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Carbon\CarbonImmutable;
use OpenPGP\OpenPGP;
use OpenPGP\Type\KeyInterface;
use SensitiveParameter;
use Throwable;

/**
 * The OpenPGP public key of a recipient (php-privacy/openpgp, RFC 9580). It is
 * accepted only when it can encrypt now: exactly one key in one armored block,
 * no private key, a valid encryption (sub)key, not expired, not revoked. The
 * armored text holds the recipient's address and is personal data: it is
 * stored encrypted (users.pgp_public_key) and never logged. The fingerprint leads
 * to the same person, so it is not stored: it is read from the key where shown.
 */
final class RecipientKey
{
    /** A public key block is a few kilobytes; larger input is refused before parsing. */
    public const MAX_BYTES = 65536;

    private function __construct(
        public readonly KeyInterface $key,
        #[SensitiveParameter] public readonly string $armored,
        public readonly string $fingerprint,
    ) {}

    /** @throws InvalidRecipientKey */
    public static function fromArmored(#[SensitiveParameter] string $armored): self
    {
        $armored = trim(str_replace("\r\n", "\n", $armored));
        if (strlen($armored) > self::MAX_BYTES) {
            throw new InvalidRecipientKey('too_large');
        }
        if (str_contains($armored, 'PRIVATE KEY BLOCK')) {
            throw new InvalidRecipientKey('private_key');
        }
        if (substr_count($armored, '-----BEGIN PGP PUBLIC KEY BLOCK-----') !== 1) {
            throw new InvalidRecipientKey(str_contains($armored, '-----BEGIN PGP PUBLIC KEY BLOCK-----') ? 'multiple_keys' : 'unreadable');
        }

        // Headers first: what the library would unpack or could not check in time never reaches it.
        ['packets' => $packets, 'revoked' => $revokedKey] = PublicKeyPackets::of($armored);
        try {
            $keys = OpenPGP::readPublicKeys($packets, false);
        } catch (Throwable) {
            throw new InvalidRecipientKey('unreadable');
        }
        if (count($keys) !== 1) {
            throw new InvalidRecipientKey($keys === [] ? 'unreadable' : 'multiple_keys');
        }
        $key = $keys[0];
        if (! $key instanceof KeyInterface || $key->isPrivate()) {
            throw new InvalidRecipientKey('private_key');
        }

        if ($revokedKey) {
            throw new InvalidRecipientKey('revoked');
        }

        try {
            $expires = $key->getExpirationTime();
        } catch (Throwable) {
            throw new InvalidRecipientKey('unreadable');
        }
        if ($expires !== null && CarbonImmutable::instance($expires)->lte(CarbonImmutable::now())) {
            throw new InvalidRecipientKey('expired');
        }

        try {
            $key->getEncryptionKeyPacket();
        } catch (Throwable) {
            throw new InvalidRecipientKey('no_encryption_key');
        }

        return new self($key, $armored, strtoupper($key->getFingerprint(true)));
    }

    /** The fingerprint of a stored key, whether or not it still encrypts; null when it cannot be read. */
    public static function fingerprintOf(#[SensitiveParameter] string $armored): ?string
    {
        try {
            $keys = OpenPGP::readPublicKeys(PublicKeyPackets::of($armored)['packets'], false);
            $key = $keys[0] ?? null;

            return $key instanceof KeyInterface ? strtoupper($key->getFingerprint(true)) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['fingerprint' => $this->fingerprint, 'armored' => '[hidden]'];
    }
}
