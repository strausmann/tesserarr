<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Passkeys;

use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * A software authenticator for the feature tests: it answers the options of
 * the server as a browser with a platform authenticator would (WebAuthn
 * Level 3, https://www.w3.org/TR/webauthn-3/), with an ES256 key pair
 * (P-256), attestation "none", a discoverable credential and user
 * verification (flags UP and UV). The JSON it returns has the shape the
 * browser sends (base64url, as @simplewebauthn/browser encodes it).
 *
 * The browser tests use Chromium's virtual authenticator instead
 * (e2e/login.spec.ts).
 */
final class VirtualAuthenticator
{
    private OpenSSLAsymmetricKey $key;

    public readonly string $credentialId;

    private int $signCount = 0;

    /** The user handle the authenticator stored with the credential at registration. */
    public ?string $userHandle = null;

    private readonly string $origin;

    /** @param  string|null  $origin  the page's origin; the application's (APP_URL) when null */
    public function __construct(?string $origin = null, private bool $userVerified = true)
    {
        $this->origin = $origin ?? rtrim((string) config('app.url'), '/');
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new RuntimeException('no EC key');
        }
        $this->key = $key;
        $this->credentialId = random_bytes(16);
    }

    /**
     * The answer to registration options (navigator.credentials.create()).
     *
     * @param  array<string, mixed>  $options  the `options` the server sent (WebAuthn::toBrowserArray)
     * @return array<string, mixed>
     */
    public function register(array $options, ?string $rpId = null): array
    {
        $rpId ??= (string) ($options['rp']['id'] ?? '');
        $this->userHandle = self::decode((string) $options['user']['id']);
        $clientData = $this->clientData('webauthn.create', (string) $options['challenge']);

        $details = openssl_pkey_get_details($this->key);
        $cose = self::cbor([
            1 => 2,          // kty: EC2
            3 => -7,         // alg: ES256
            -1 => 1,         // crv: P-256
            -2 => ['bytes' => str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)],
            -3 => ['bytes' => str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)],
        ]);
        $authData = hash('sha256', $rpId, true)
            .chr($this->flags() | 0x40)                // AT: attested credential data follows
            .pack('N', $this->signCount)
            .str_repeat("\0", 16)                       // AAGUID
            .pack('n', strlen($this->credentialId)).$this->credentialId
            .$cose;
        $attestation = self::cbor(['fmt' => 'none', 'attStmt' => ['map' => []], 'authData' => ['bytes' => $authData]]);

        return [
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'attestationObject' => self::encode($attestation),
                'transports' => ['internal'],
            ],
            'clientExtensionResults' => [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    /**
     * The answer to request options (navigator.credentials.get()).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function assert(array $options, ?string $rpId = null): array
    {
        $rpId ??= (string) ($options['rpId'] ?? '');
        $this->signCount++;
        $clientData = $this->clientData('webauthn.get', (string) $options['challenge']);
        $authData = hash('sha256', $rpId, true).chr($this->flags()).pack('N', $this->signCount);
        if (! openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('could not sign');
        }

        return [
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'authenticatorData' => self::encode($authData),
                'signature' => self::encode($signature),
                'userHandle' => $this->userHandle === null ? null : self::encode($this->userHandle),
            ],
            'clientExtensionResults' => [],
            'authenticatorAttachment' => 'platform',
        ];
    }

    /** Answers from now on with user presence only (no PIN, no biometrics). */
    public function withoutUserVerification(): self
    {
        $this->userVerified = false;

        return $this;
    }

    private function flags(): int
    {
        return 0x01 | ($this->userVerified ? 0x04 : 0x00);
    }

    private function clientData(string $type, string $challenge): string
    {
        return (string) json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }

    /**
     * CBOR (RFC 8949) for what WebAuthn needs: integers, text, byte strings
     * (['bytes' => …]) and maps (PHP arrays; ['map' => []] for an empty one).
     */
    private static function cbor(mixed $value): string
    {
        if (is_int($value)) {
            return $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value);
        }
        if (is_string($value)) {
            return self::head(3, strlen($value)).$value;
        }
        if (is_array($value) && array_key_exists('bytes', $value) && count($value) === 1) {
            return self::head(2, strlen($value['bytes'])).$value['bytes'];
        }
        if (is_array($value) && array_key_exists('map', $value) && count($value) === 1) {
            $value = $value['map'];
        }
        if (is_array($value)) {
            $out = self::head(5, count($value));
            foreach ($value as $k => $v) {
                $out .= self::cbor($k).self::cbor($v);
            }

            return $out;
        }

        throw new RuntimeException('unsupported CBOR value');
    }

    private static function head(int $major, int $length): string
    {
        $major <<= 5;

        return match (true) {
            $length < 24 => chr($major | $length),
            $length < 0x100 => chr($major | 24).chr($length),
            $length < 0x10000 => chr($major | 25).pack('n', $length),
            default => chr($major | 26).pack('N', $length),
        };
    }
}
