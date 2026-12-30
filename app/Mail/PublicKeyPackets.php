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
 * The packets of an armored public key, looked at before the OpenPGP library
 * reads them: only the headers, never a content. The library unpacks a
 * compressed packet wherever it finds one (a few kilobytes become gigabytes)
 * and checks every signature of a key, so a key is refused here when it holds
 * a packet that has no place in a public key, a packet of unstated length,
 * too many packets, or key material larger than any real key.
 */
final class PublicKeyPackets
{
    /** A real key has a few dozen: user ids, subkeys and the signatures over them. */
    public const MAX_PACKETS = 200;

    /** An RSA key of 16384 bits is about 2 KiB. */
    public const MAX_KEY_BYTES = 4096;

    /** Signature, public key, marker, trust, user id, public subkey, user attribute, padding (RFC 9580, 5). */
    private const PUBLIC = [2, 6, 10, 12, 13, 14, 17, 21];

    /** Secret key and secret subkey. */
    private const SECRET = [5, 7];

    /**
     * The binary packets of $armored, for the library to read.
     *
     * @throws InvalidRecipientKey
     */
    public static function of(#[SensitiveParameter] string $armored): string
    {
        try {
            $bytes = Armor::decode($armored)->assert(ArmorType::PublicKey)->getData();
        } catch (Throwable) {
            throw new InvalidRecipientKey('unreadable');
        }

        $length = strlen($bytes);
        $count = 0;
        for ($at = 0; $at < $length; $at += $size) {
            if (++$count > self::MAX_PACKETS) {
                throw new InvalidRecipientKey('too_large');
            }
            [$tag, $header, $body] = self::header($bytes, $at);
            if (in_array($tag, self::SECRET, true)) {
                throw new InvalidRecipientKey('private_key');
            }
            if (! in_array($tag, self::PUBLIC, true)) {
                throw new InvalidRecipientKey('unreadable');
            }
            if (($tag === 6 || $tag === 14) && $body > self::MAX_KEY_BYTES) {
                throw new InvalidRecipientKey('too_large');
            }
            $size = $header + $body;
        }
        if ($count === 0) {
            throw new InvalidRecipientKey('unreadable');
        }

        return $bytes;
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
