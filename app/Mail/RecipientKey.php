<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use SensitiveParameter;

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
        #[SensitiveParameter] public readonly string $armored,
        public readonly string $fingerprint,
        public readonly KeyFacts $facts,
    ) {}

    /**
     * The shape of the block first (PublicKeyPackets), then the library in a process with limits (KeyCheck). The key
     * is never read by the library in this process.
     *
     * @throws InvalidRecipientKey also when the check did not come to an end: a key handed in must pass it
     */
    public static function fromArmored(#[SensitiveParameter] string $armored): self
    {
        try {
            return self::checked($armored);
        } catch (KeyCheckFailed $failed) {
            throw new InvalidRecipientKey(match (true) {
                $failed->running => 'running',
                $failed->busy => 'busy',
                default => 'too_costly',
            });
        }
    }

    /**
     * For a key that is stored already, before a mail to it is queued: throws only when the check says the key cannot
     * be used. A check without a result says nothing about the key; the worker checks again when it sends, and never
     * sends in plain text.
     *
     * @param  bool  $tellRunning  for a request a person makes: a check of the same account that runs already is told,
     *                             instead of going on unchecked
     * @return string the block as a mail takes it
     *
     * @throws InvalidRecipientKey
     * @throws KeyCheckFailed only with $tellRunning, while a check of the signed-in account runs
     */
    public static function assertUsable(#[SensitiveParameter] string $armored, bool $tellRunning = false): string
    {
        try {
            self::checked($armored);
        } catch (KeyCheckFailed $failed) {
            if ($tellRunning && $failed->running) {
                throw $failed;
            }
            // See above.
        }

        return self::normalise($armored);
    }

    /**
     * @throws InvalidRecipientKey
     * @throws KeyCheckFailed
     */
    private static function checked(#[SensitiveParameter] string $armored): self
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

        return new self($armored, (string) $facts->fingerprint, $facts);
    }

    /** What is known of a stored key, also of one that cannot be used; null when the check did not come to an end. */
    public static function factsOf(#[SensitiveParameter] string $armored): ?KeyFacts
    {
        try {
            $armored = self::normalise($armored);
            PublicKeyPackets::assert($armored);

            return app(KeyCheck::class)->facts($armored);
        } catch (InvalidRecipientKey $invalid) {
            return new KeyFacts($invalid->reason);
        } catch (KeyCheckFailed) {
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
