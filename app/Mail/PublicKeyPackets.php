<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use OpenPGP\Common\Armor;
use OpenPGP\Enum\ArmorType;
use SensitiveParameter;
use Throwable;

/**
 * The shape of an armored public key, from the packet headers alone, before the
 * OpenPGP library reads it: one public key, at most MAX_PACKETS packets, and no
 * packet that has no place in a public key (compressed and encrypted data would
 * be unpacked). Nothing is judged and nothing is changed here: what a signature
 * means, and whether the key is revoked or expired, the library decides, under
 * the limits of KeyCheck.
 */
final class PublicKeyPackets
{
    /** Widely certified keys carry some hundred certifications of others. */
    public const MAX_PACKETS = 1000;

    private const PRIMARY = 6;

    /** Signature, public key, marker, trust, user id, public subkey, user attribute, padding (RFC 9580, 5). */
    private const PUBLIC = [2, self::PRIMARY, 10, 12, 13, 14, 17, 21];

    /** Secret key and secret subkey. */
    private const SECRET = [5, 7];

    /** @throws InvalidRecipientKey */
    public static function assert(#[SensitiveParameter] string $armored): void
    {
        try {
            $bytes = Armor::decode($armored)->assert(ArmorType::PublicKey)->getData();
        } catch (Throwable) {
            throw new InvalidRecipientKey('unreadable');
        }

        $primaries = 0;
        $length = strlen($bytes);
        for ($at = 0, $packets = 0; $at < $length; $at += $header + $body, $packets++) {
            if ($packets === self::MAX_PACKETS) {
                throw new InvalidRecipientKey('too_large');
            }
            [$tag, $header, $body] = self::header($bytes, $at);
            if (in_array($tag, self::SECRET, true)) {
                throw new InvalidRecipientKey('private_key');
            }
            if (! in_array($tag, self::PUBLIC, true) || ($packets === 0 && $tag !== self::PRIMARY)) {
                throw new InvalidRecipientKey('unreadable');
            }
            if ($tag === self::PRIMARY && ++$primaries > 1) {
                throw new InvalidRecipientKey('multiple_keys');
            }
        }
        if ($primaries === 0) {
            throw new InvalidRecipientKey('unreadable');
        }
    }

    /**
     * The tag, the length of the header and the length of the body of the packet at $at; the whole
     * packet lies inside $bytes.
     *
     * @return array{int, int, int}
     *
     * @throws InvalidRecipientKey
     */
    private static function header(string $bytes, int $at): array
    {
        $octet = static fn (int $offset): int => $offset < strlen($bytes)
            ? ord($bytes[$offset])
            : throw new InvalidRecipientKey('unreadable');

        $first = $octet($at);
        if (($first & 0x80) === 0) {
            throw new InvalidRecipientKey('unreadable');
        }

        if (($first & 0x40) !== 0) {
            $tag = $first & 0x3F;
            $one = $octet($at + 1);
            [$header, $body] = match (true) {
                $one < 192 => [2, $one],
                $one < 224 => [3, (($one - 192) << 8) + $octet($at + 2) + 192],
                $one === 255 => [6, ($octet($at + 2) << 24) | ($octet($at + 3) << 16) | ($octet($at + 4) << 8) | $octet($at + 5)],
                // A partial length: only for data packets, none of which belongs here.
                default => throw new InvalidRecipientKey('unreadable'),
            };
        } else {
            $tag = ($first & 0x3C) >> 2;
            [$header, $body] = match ($first & 0x03) {
                0 => [2, $octet($at + 1)],
                1 => [3, ($octet($at + 1) << 8) | $octet($at + 2)],
                2 => [5, ($octet($at + 1) << 24) | ($octet($at + 2) << 16) | ($octet($at + 3) << 8) | $octet($at + 4)],
                default => throw new InvalidRecipientKey('unreadable'),
            };
        }
        if ($at + $header + $body > strlen($bytes)) {
            throw new InvalidRecipientKey('unreadable');
        }

        return [$tag, $header, $body];
    }
}
