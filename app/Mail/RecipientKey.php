<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use OpenPGP\OpenPGP;
use OpenPGP\Type\KeyInterface;
use SensitiveParameter;
use Throwable;

/**
 * The OpenPGP public key of a recipient (php-privacy/openpgp, RFC 9580). It is
 * accepted only when it can encrypt now: exactly one key in one armored block,
 * no private key, a valid encryption (sub)key, not expired, not revoked. The
 * armored text holds the recipient's address and is personal data: it is
 * stored encrypted (users.pgp_public_key) and never logged. What pages show of
 * it (KeyFacts) is stored encrypted beside it.
 */
final class RecipientKey
{
    /** A public key block is a few kilobytes; larger input is refused before parsing. */
    public const MAX_BYTES = 65536;

    private function __construct(
        public readonly KeyInterface $key,
        #[SensitiveParameter] public readonly string $armored,
        public readonly string $fingerprint,
        public readonly KeyFacts $facts,
    ) {}

    /**
     * The shape of the block first (PublicKeyPackets), then the library in a process with limits (KeyCheck). Only a
     * key that passed both is read here, for the encryption: what was checked in time there is checked in time here.
     *
     * @throws InvalidRecipientKey
     */
    public static function fromArmored(#[SensitiveParameter] string $armored): self
    {
        $armored = self::normalise($armored);
        if (strlen($armored) > self::MAX_BYTES) {
            throw new InvalidRecipientKey('too_large');
        }
        if (str_contains($armored, 'PRIVATE KEY BLOCK')) {
            throw new InvalidRecipientKey('private_key');
        }
        if (substr_count($armored, '-----BEGIN PGP PUBLIC KEY BLOCK-----') !== 1) {
            throw new InvalidRecipientKey(str_contains($armored, '-----BEGIN PGP PUBLIC KEY BLOCK-----') ? 'multiple_keys' : 'unreadable');
        }
        PublicKeyPackets::assert($armored);

        $facts = app(KeyCheck::class)->facts($armored);
        if ($facts->reason !== null) {
            throw new InvalidRecipientKey($facts->reason);
        }
        try {
            $key = OpenPGP::readPublicKeys($armored)[0];
        } catch (Throwable) {
            throw new InvalidRecipientKey('unreadable');
        }

        return new self($key, $armored, (string) $facts->fingerprint, $facts);
    }

    /** What is known of a stored key, also of one that no longer encrypts; null when the check tells nothing. */
    public static function factsOf(#[SensitiveParameter] string $armored): ?KeyFacts
    {
        try {
            $armored = self::normalise($armored);
            PublicKeyPackets::assert($armored);

            return app(KeyCheck::class)->facts($armored);
        } catch (InvalidRecipientKey) {
            return null;
        }
    }

    private static function normalise(string $armored): string
    {
        return trim(str_replace("\r\n", "\n", $armored));
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['fingerprint' => $this->fingerprint, 'armored' => '[hidden]'];
    }
}
