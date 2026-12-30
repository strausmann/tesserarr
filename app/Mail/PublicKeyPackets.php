<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use OpenPGP\Common\Armor;
use OpenPGP\Enum\ArmorType;
use OpenPGP\Enum\Ecc;
use OpenPGP\Packet\PublicKey;
use OpenPGP\Packet\Signature;
use SensitiveParameter;
use Throwable;

/**
 * The packets of an armored public key, judged before the OpenPGP library reads
 * them, and cut down to what it needs to encrypt.
 *
 * The library takes a key as it comes: it reads compressed data wherever it finds
 * it, and it checks every signature with whatever sizes the key names. So a key is
 * refused here when it holds a packet that has no place in a public key, a packet
 * of unstated length, parameters no real key has, or more signatures than a real
 * key needs to have checked. Left out are
 * the certifications of other keys (never checked), and revoked user ids and
 * subkeys with their revocations. A revocation of the key itself is answered
 * here: the library never checks a revocation.
 */
final class PublicKeyPackets
{
    /** Widely certified keys carry some hundred certifications of others; reading a header costs next to nothing. */
    public const MAX_PACKETS = 1000;

    /** The key and its subkeys: each is loaded as a key when read. */
    public const MAX_KEYS = 32;

    /**
     * The signatures the library checks: those of the key itself over itself, its user ids and subkeys. A key with
     * several user ids that was renewed for years has some dozens; a check takes a few milliseconds at most.
     */
    public const MAX_SIGNATURES = 100;

    /** An RSA key of 8192 bits is about 1 KiB. */
    public const MAX_KEY_BYTES = 4096;

    /** What GnuPG makes at most (`--enable-large-rsa`); the same for ElGamal, which GnuPG ends at 4096. */
    public const MAX_MODULUS_BITS = 8192;

    /** Every real key has 65537 or a smaller number; OpenSSL refuses more than 64 bits on large keys as well. */
    public const MAX_RSA_EXPONENT_BITS = 64;

    /** FIPS 186-4: a prime of at most 3072 bits with a group order of 160, 224 or 256 bits. */
    public const MAX_DSA_PRIME_BITS = 3072;

    private const DSA_ORDER_BITS = [160, 224, 256];

    /** Signature, public key, marker, trust, user id, public subkey, user attribute, padding (RFC 9580, 5). */
    private const PUBLIC = [2, 6, 10, 12, 13, 14, 17, 21];

    /** Secret key and secret subkey. */
    private const SECRET = [5, 7];

    /**
     * The binary packets of $armored for the library to read, and whether the key is revoked.
     *
     * @return array{packets: string, revoked: bool}
     *
     * @throws InvalidRecipientKey
     */
    public static function of(#[SensitiveParameter] string $armored): array
    {
        try {
            $bytes = Armor::decode($armored)->assert(ArmorType::PublicKey)->getData();
        } catch (Throwable) {
            throw new InvalidRecipientKey('unreadable');
        }

        $primary = null;
        $issuer = '';
        $revoked = false;
        $direct = '';
        /** @var list<array{string, bool}> $users the packets of each user id, and whether it is revoked */
        $users = [];
        /** @var list<array{string, bool}> $subkeys */
        $subkeys = [];
        $checked = 0;
        foreach (self::split($bytes) as [$tag, $packet, $body]) {
            if ($primary === null) {
                if ($tag !== 6) {
                    throw new InvalidRecipientKey('unreadable');
                }
                self::assertKey($body);
                try {
                    $issuer = PublicKey::fromBytes($body)->getKeyID();
                } catch (Throwable) {
                    throw new InvalidRecipientKey('unreadable');
                }
                $primary = $packet;

                continue;
            }
            if ($tag === 6) {
                throw new InvalidRecipientKey('multiple_keys');
            }
            if ($tag === 13 || $tag === 17) {
                $users[] = [$packet, false];
            } elseif ($tag === 14) {
                self::assertKey($body);
                $subkeys[] = [$packet, false];
            } elseif ($tag === 2) {
                try {
                    $own = Signature::fromBytes($body)->getIssuerKeyID() === $issuer;
                } catch (Throwable) {
                    throw new InvalidRecipientKey('unreadable');
                }
                // The signature type (RFC 9580, 5.2.1); the library gives it to the last user id or subkey.
                $type = ord($body[1]);
                if ($type === 0x20) {
                    $revoked = true;
                } elseif ($type === 0x30 && $users !== []) {
                    $users[array_key_last($users)][1] = true;
                } elseif ($type === 0x28 && $subkeys !== []) {
                    $subkeys[array_key_last($subkeys)][1] = true;
                } elseif ($own && $type === 0x1F) {
                    $direct .= $packet;
                    $checked++;
                } elseif ($own && $type >= 0x10 && $type <= 0x13 && $users !== []) {
                    $users[array_key_last($users)][0] .= $packet;
                    $checked++;
                } elseif ($own && $type === 0x18 && $subkeys !== []) {
                    $subkeys[array_key_last($subkeys)][0] .= $packet;
                    $checked++;
                }
                if ($checked > self::MAX_SIGNATURES) {
                    throw new InvalidRecipientKey('too_large');
                }
            }
        }
        if ($primary === null) {
            throw new InvalidRecipientKey('unreadable');
        }

        $packets = $primary.$direct;
        foreach ([...$users, ...$subkeys] as [$group, $groupRevoked]) {
            if (! $groupRevoked) {
                $packets .= $group;
            }
        }

        return ['packets' => $packets, 'revoked' => $revoked];
    }

    /**
     * Every packet as [tag, the whole packet, its body], after the checks that need only the headers.
     *
     * @return list<array{int, string, string}>
     *
     * @throws InvalidRecipientKey
     */
    private static function split(string $bytes): array
    {
        $packets = [];
        $keys = 0;
        $length = strlen($bytes);
        for ($at = 0; $at < $length; $at += $header + $body) {
            if (count($packets) === self::MAX_PACKETS) {
                throw new InvalidRecipientKey('too_large');
            }
            [$tag, $header, $body] = self::header($bytes, $at);
            if (in_array($tag, self::SECRET, true)) {
                throw new InvalidRecipientKey('private_key');
            }
            if (! in_array($tag, self::PUBLIC, true)) {
                throw new InvalidRecipientKey('unreadable');
            }
            if (($tag === 6 || $tag === 14) && ($body > self::MAX_KEY_BYTES || ++$keys > self::MAX_KEYS)) {
                throw new InvalidRecipientKey('too_large');
            }
            $packets[] = [$tag, substr($bytes, $at, $header + $body), substr($bytes, $at + $header, $body)];
        }

        // Marker, trust and padding carry nothing of the key.
        return array_values(array_filter($packets, static fn (array $packet) => ! in_array($packet[0], [10, 12, 21], true)));
    }

    /**
     * The version, the algorithm and the size of its parameters of a key or subkey packet (RFC 9580, 5.5).
     *
     * @throws InvalidRecipientKey
     */
    private static function assertKey(string $body): void
    {
        $version = $body === '' ? 0 : ord($body[0]);
        if (($version !== 4 && $version !== 6) || strlen($body) < 7) {
            throw new InvalidRecipientKey('unsupported');
        }
        $algorithm = ord($body[5]);
        $at = $version === 6 ? 10 : 6;

        switch ($algorithm) {
            case 1:
            case 2:
            case 3:
                $modulus = self::mpiBits($body, $at);
                $exponent = self::mpiBits($body, $at);
                if ($modulus > self::MAX_MODULUS_BITS || $exponent > self::MAX_RSA_EXPONENT_BITS) {
                    throw new InvalidRecipientKey('unsupported');
                }
                break;
            case 16:
                $prime = self::mpiBits($body, $at);
                if ($prime > self::MAX_MODULUS_BITS || max(self::mpiBits($body, $at), self::mpiBits($body, $at)) > $prime) {
                    throw new InvalidRecipientKey('unsupported');
                }
                break;
            case 17:
                $prime = self::mpiBits($body, $at);
                $order = self::mpiBits($body, $at);
                if ($prime > self::MAX_DSA_PRIME_BITS || ! in_array($order, self::DSA_ORDER_BITS, true)
                    || max(self::mpiBits($body, $at), self::mpiBits($body, $at)) > $prime) {
                    throw new InvalidRecipientKey('unsupported');
                }
                break;
            case 18:
            case 19:
            case 22:
                $curve = substr($body, $at + 1, ord($body[$at] ?? "\0"));
                foreach (Ecc::cases() as $known) {
                    if ($known->encodeOid() === $curve) {
                        return;
                    }
                }
                throw new InvalidRecipientKey('unsupported');
            case 25:
            case 26:
            case 27:
            case 28:
                // X25519, X448, Ed25519, Ed448: a fixed number of bytes.
                break;
            default:
                throw new InvalidRecipientKey('unsupported');
        }
    }

    /**
     * The bits of the multiprecision integer at $at, which moves behind it. Only the canonical form passes (the
     * first bit counted is set): the library finds the next number by the value, not by the stated length.
     *
     * @throws InvalidRecipientKey
     */
    private static function mpiBits(string $body, int &$at): int
    {
        if ($at + 2 > strlen($body)) {
            throw new InvalidRecipientKey('unreadable');
        }
        $bits = (ord($body[$at]) << 8) | ord($body[$at + 1]);
        $length = ($bits + 7) >> 3;
        if ($bits === 0 || $at + 2 + $length > strlen($body) || ord($body[$at + 2]) >> (($bits - 1) % 8) !== 1) {
            throw new InvalidRecipientKey('unreadable');
        }
        $at += 2 + $length;

        return $bits;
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
