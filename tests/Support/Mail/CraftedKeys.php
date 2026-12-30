<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Mail;

use OpenPGP\Common\Armor;
use OpenPGP\Enum\ArmorType;

/**
 * Key blocks written packet by packet, for what a key generator does not make:
 * parameters of a size no real key has and signatures that fail only at the
 * public key operation (their two quick-check bytes are right).
 */
final class CraftedKeys
{
    public const RSA = 1;

    public const DSA = 17;

    public const ELGAMAL = 16;

    public const ECDSA = 19;

    private const TIME = 1_700_000_000;

    /** A multiprecision integer of exactly $bits bits (RFC 9580, 3.2). */
    public static function mpi(int $bits): string
    {
        $bytes = str_repeat("\x5A", intdiv($bits + 7, 8));
        $top = 1 << (($bits - 1) % 8);
        $bytes[0] = chr($top | (ord($bytes[0]) & ($top - 1)));
        $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) | 1);

        return pack('n', $bits).$bytes;
    }

    public static function rsa(int $modulusBits, int $exponentBits = 17): string
    {
        return self::mpi($modulusBits).($exponentBits === 17 ? pack('n', 17)."\x01\x00\x01" : self::mpi($exponentBits));
    }

    public static function dsa(int $p, int $q): string
    {
        return self::mpi($p).self::mpi($q).self::mpi($p - 8).self::mpi($p - 9);
    }

    public static function elgamal(int $p): string
    {
        return self::mpi($p).self::mpi(2).self::mpi($p - 9);
    }

    /** An elliptic curve key of the curve with the dotted identifier bytes $oid. */
    public static function ec(string $oid): string
    {
        return chr(strlen($oid)).$oid.self::mpi(515);
    }

    public static function body(int $algorithm, string $material, int $version = 4): string
    {
        return chr($version).pack('N', self::TIME).chr($algorithm).($version === 6 ? pack('N', strlen($material)) : '').$material;
    }

    public static function packet(int $tag, string $body): string
    {
        return chr(0xC0 | $tag).chr(0xFF).pack('N', strlen($body)).$body;
    }

    /**
     * A v4 signature of $type by the key with $primaryBody over that key and $data, well-formed up to the public
     * key operation.
     */
    public static function signature(string $primaryBody, int $type, string $data = '', ?string $issuer = null, int $salt = 0): string
    {
        $algorithm = ord($primaryBody[5]);
        $signed = "\x99".pack('n', strlen($primaryBody)).$primaryBody;
        $hashed = "\x05\x02".pack('N', self::TIME + $salt)."\x09\x10".($issuer ?? substr(sha1($signed, true), 12, 8));
        $head = "\x04".chr($type).chr($algorithm)."\x08".pack('n', strlen($hashed)).$hashed;
        $hash = hash('sha256', $signed.$data.$head."\x04\xFF".pack('N', strlen($head)), true);
        $value = self::mpi(1000);

        return self::packet(2, $head.pack('n', 0).substr($hash, 0, 2).$value);
    }

    public static function armor(string ...$packets): string
    {
        return Armor::encode(ArmorType::PublicKey, implode('', $packets));
    }
}
