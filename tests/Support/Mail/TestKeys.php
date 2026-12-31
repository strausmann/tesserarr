<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Mail;

use DateTimeImmutable;
use OpenPGP\Enum\Ecc;
use OpenPGP\Enum\KeyType;
use OpenPGP\OpenPGP;
use OpenPGP\Type\PrivateKeyInterface;
use RuntimeException;
use Symfony\Component\Mime\Email;

/**
 * OpenPGP keys made in the test (php-privacy, v4 Ed25519/Curve25519; no key
 * is committed) and GnuPG for the interoperability check. Generating takes
 * seconds, so each kind is made once per process.
 */
final class TestKeys
{
    /** @var array<string, PrivateKeyInterface> */
    private static array $made = [];

    public const PASSPHRASE = 'test-passphrase';

    /** @return array{0: string, 1: PrivateKeyInterface} armored public key, unlocked private key */
    public static function pair(string $kind = 'normal'): array
    {
        $key = self::$made[$kind] ??= match ($kind) {
            'normal' => OpenPGP::generateKey(['Test <recipient@example.invalid>'], self::PASSPHRASE, KeyType::Ecc, curve: Ecc::Ed25519),
            'second' => OpenPGP::generateKey(['Second <second@example.invalid>'], self::PASSPHRASE, KeyType::Ecc, curve: Ecc::Ed25519),
            'sign-only' => OpenPGP::generateKey(['Sign <sign@example.invalid>'], self::PASSPHRASE, KeyType::Ecc, curve: Ecc::Ed25519, signOnly: true),
            'expired' => OpenPGP::generateKey(['Old <old@example.invalid>'], self::PASSPHRASE, KeyType::Ecc, curve: Ecc::Ed25519, keyExpiry: 86400, time: new DateTimeImmutable('-3 days')),
            'revoked' => self::revoked(),
            default => throw new RuntimeException("No test key of kind {$kind}."),
        };
        $unlocked = $key->decrypt(self::PASSPHRASE);

        return [$key->toPublic()->armor(), $unlocked];
    }

    private static function revoked(): PrivateKeyInterface
    {
        $key = OpenPGP::generateKey(['Gone <gone@example.invalid>'], self::PASSPHRASE, KeyType::Ecc, curve: Ecc::Ed25519);
        $revoked = $key->revokeBy($key->decrypt(self::PASSPHRASE));
        if (! $revoked instanceof PrivateKeyInterface) {
            throw new RuntimeException('Revoking the test key failed.');
        }

        return $revoked;
    }

    /** The armored OpenPGP message inside a PGP/MIME mail. */
    public static function payloadOf(Email|string $mail): string
    {
        $text = is_string($mail) ? $mail : $mail->toString();
        if (preg_match('/-----BEGIN PGP MESSAGE-----.*?-----END PGP MESSAGE-----/s', $text, $found) !== 1) {
            throw new RuntimeException('The mail holds no PGP message.');
        }

        return str_replace("\r\n", "\n", $found[0]);
    }

    public static function decrypt(PrivateKeyInterface $key, Email|string $mail): string
    {
        return OpenPGP::decryptMessage(self::payloadOf($mail), [$key])->getLiteralData()->getData();
    }

    public static function gpgAvailable(): bool
    {
        return trim((string) shell_exec('command -v gpg 2>/dev/null')) !== '';
    }

    /**
     * A v4 key made by GnuPG itself (its default algorithms), in a throwaway
     * GNUPGHOME.
     *
     * @return array{home: string, public: string}
     */
    public static function gpgKey(): array
    {
        $home = sys_get_temp_dir().'/tesserarr-gpg-'.bin2hex(random_bytes(4));
        mkdir($home, 0700);
        self::gpg($home, ['--quick-generate-key', 'GnuPG <gnupg@example.invalid>', 'default', 'default', 'never']);
        $public = self::gpg($home, ['--armor', '--export', 'gnupg@example.invalid']);

        return ['home' => $home, 'public' => $public];
    }

    /** `gpg --batch --decrypt` of the PGP message of $mail. */
    public static function gpgDecrypt(string $home, Email|string $mail): string
    {
        $file = $home.'/message.asc';
        file_put_contents($file, self::payloadOf($mail));

        return self::gpg($home, ['--decrypt', $file]);
    }

    /** @param list<string> $arguments */
    private static function gpg(string $home, array $arguments): string
    {
        $command = ['gpg', '--homedir', $home, '--batch', '--yes', '--pinentry-mode', 'loopback', '--passphrase', '', ...$arguments];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('gpg did not start.');
        }
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('gpg failed: '.$err);
        }

        return $out;
    }
}
