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
 * What the OpenPGP library says about a public key: whether it can encrypt, and
 * the fingerprint, expiry and encryption (sub)key that pages show without
 * reading the key again. Stored encrypted beside the key: a fingerprint leads to
 * a person.
 */
final class KeyFacts
{
    public function __construct(
        public readonly ?string $reason,
        #[SensitiveParameter] public readonly ?string $fingerprint = null,
        public readonly ?int $expiresAt = null,
        #[SensitiveParameter] public readonly ?string $encryptionKeyId = null,
    ) {}

    /**
     * Asks the library. It checks signatures with whatever the key names, so this runs only in the process of
     * KeyCheck, which ends it when it takes too long or too much memory. Needs no framework.
     */
    public static function judge(#[SensitiveParameter] string $armored): self
    {
        try {
            $keys = OpenPGP::readPublicKeys($armored);
        } catch (Throwable) {
            return new self('unreadable');
        }
        if (count($keys) !== 1) {
            return new self($keys === [] ? 'unreadable' : 'multiple_keys');
        }
        $key = $keys[0];
        if (! $key instanceof KeyInterface || $key->isPrivate()) {
            return new self('private_key');
        }

        try {
            $fingerprint = strtoupper($key->getFingerprint(true));
            $revoked = $key->isRevoked();
            $expires = $key->getExpirationTime()?->getTimestamp();
        } catch (Throwable) {
            return new self('unreadable');
        }
        if ($revoked) {
            return new self('revoked', $fingerprint, $expires);
        }
        if ($expires !== null && $expires <= time()) {
            return new self('expired', $fingerprint, $expires);
        }

        try {
            $encryption = strtoupper(bin2hex($key->getEncryptionKeyPacket()->getKeyID()));
        } catch (Throwable) {
            return new self('no_encryption_key', $fingerprint, $expires);
        }

        return new self(null, $fingerprint, $expires, $encryption);
    }

    /** `usable`, or the reason of InvalidRecipientKey why it does not encrypt now. */
    public function state(): string
    {
        if ($this->reason === null || $this->reason === 'expired') {
            return $this->expiresAt !== null && $this->expiresAt <= now()->getTimestamp() ? 'expired' : 'usable';
        }

        return $this->reason;
    }

    /** @return array{reason: ?string, fingerprint: ?string, expires_at: ?int, encryption_key_id: ?string} */
    public function toArray(): array
    {
        return ['reason' => $this->reason, 'fingerprint' => $this->fingerprint, 'expires_at' => $this->expiresAt, 'encryption_key_id' => $this->encryptionKeyId];
    }

    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! array_key_exists('reason', $data)) {
            return null;
        }

        return new self(
            is_string($data['reason']) ? $data['reason'] : null,
            is_string($data['fingerprint'] ?? null) ? $data['fingerprint'] : null,
            is_int($data['expires_at'] ?? null) ? $data['expires_at'] : null,
            is_string($data['encryption_key_id'] ?? null) ? $data['encryption_key_id'] : null,
        );
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['reason' => (string) $this->reason, 'fingerprint' => '[hidden]'];
    }
}
