<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Header;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The environment settings of the header sign-in (config `tesserarr.header_auth`),
 * checked once when it is built.
 *
 * - No secret: the method is not set up (`configured()` is false) and every
 *   request is refused. A secret that is set must be at least MIN_SECRET_BYTES
 *   long (the value as written, in bytes): shorter, and the process does not
 *   start, with the variable and the minimum in the message (Go audit #5.2).
 * - The proxies are addresses or CIDR ranges; one that is none stops the
 *   start as well, so a typo cannot silently shrink or widen the list.
 * - The portal preset and the three header names (subject, name, email); the
 *   names set one by one win over the preset.
 * - With a secret, a subject header is required: a portal whose preset names no
 *   stable key needs TESSERARR_HEADER_AUTH_HEADER_SUBJECT, or the process does
 *   not start (ADR-0010, rule 4).
 */
final readonly class HeaderAuthConfig
{
    public const MIN_SECRET_BYTES = 32;

    /** The longest subject header name: with `header:` it is the provider key of the identity, a 64 character column. */
    public const SUBJECT_HEADER_MAX = 57;

    public const DEFAULT_SECRET_HEADER = 'X-Tesserarr-Header-Auth';

    /**
     * @param  list<string>  $proxies
     */
    private function __construct(
        private string $secret,
        public string $secretHeader,
        public array $proxies,
        public HeaderPreset $preset,
        public string $subjectHeader,
        public ?string $nameHeader,
        public ?string $emailHeader,
    ) {}

    /**
     * @param  array<string, mixed>  $config  the `tesserarr.header_auth` configuration
     *
     * @throws HeaderAuthMisconfigured
     */
    public static function fromConfig(#[\SensitiveParameter] array $config): self
    {
        $secret = self::text($config['secret'] ?? null);
        if ($secret !== '' && strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new HeaderAuthMisconfigured(
                'secret_too_short',
                sprintf('TESSERARR_HEADER_AUTH_SECRET must be at least %d bytes long (it is %d).', self::MIN_SECRET_BYTES, strlen($secret)),
            );
        }

        // A repeated header line reaches PHP joined with ", " (FrankenPHP): a secret with a comma could be forged from two values.
        if (str_contains($secret, ',')) {
            throw new HeaderAuthMisconfigured('secret_has_comma', 'TESSERARR_HEADER_AUTH_SECRET must not contain a comma.');
        }

        $secretHeader = self::headerName($config['secret_header'] ?? null, 'TESSERARR_HEADER_AUTH_SECRET_HEADER') ?? self::DEFAULT_SECRET_HEADER;

        $proxies = [];
        foreach ((array) ($config['proxies'] ?? []) as $proxy) {
            $proxy = self::text($proxy);
            if (! self::isAddressOrRange($proxy)) {
                throw new HeaderAuthMisconfigured('proxy_invalid', 'TESSERARR_HEADER_AUTH_PROXIES holds an entry that is no IP address or CIDR range.');
            }
            $proxies[] = $proxy;
        }

        $presetKey = self::text($config['preset'] ?? null);
        $preset = $presetKey === '' ? HeaderPresets::find(HeaderPresets::DEFAULT) : HeaderPresets::find($presetKey);
        if ($preset === null) {
            throw new HeaderAuthMisconfigured('preset_unknown', 'TESSERARR_HEADER_AUTH_PRESET is not a known portal (one of: '.implode(', ', HeaderPresets::keys()).').');
        }

        $headers = (array) ($config['headers'] ?? []);

        $subject = self::headerName($headers['subject'] ?? null, 'TESSERARR_HEADER_AUTH_HEADER_SUBJECT', self::SUBJECT_HEADER_MAX);
        // ADR-0010 point 4: a portal that sends a user name as the key is set up only on purpose.
        if ($secret !== '' && $subject === null && ! $preset->stable) {
            throw new HeaderAuthMisconfigured('subject_header_required', sprintf(
                'TESSERARR_HEADER_AUTH_HEADER_SUBJECT must be set for this portal (%1$s): it sends no key that stays with a person. '
                .'A name that is given to somebody else in the portal signs them in to the old account. '
                .'Set %2$s to accept that, or name a header that never changes; see "Sign-in methods" in the documentation.',
                $presetKey,
                $preset->subject,
            ));
        }

        return new self(
            $secret,
            $secretHeader,
            $proxies,
            $preset,
            $subject ?? $preset->subject,
            self::headerName($headers['name'] ?? null, 'TESSERARR_HEADER_AUTH_HEADER_NAME') ?? $preset->name,
            self::headerName($headers['email'] ?? null, 'TESSERARR_HEADER_AUTH_HEADER_EMAIL') ?? $preset->email,
        );
    }

    /** Whether a secret is set: without one the method is not set up and refuses every request. */
    public function configured(): bool
    {
        return $this->secret !== '';
    }

    /**
     * Why no request can pass at all, or null when one can: no shared secret
     * (not set up), or no trusted proxy (nobody is a trusted peer). The one
     * answer for HeaderAuthMiddleware and for LoginMethodGuard, which counts
     * a header identity as a way in only while this is null.
     *
     * @return HeaderSignInFailed::NOT_CONFIGURED|HeaderSignInFailed::UNTRUSTED_PEER|null
     */
    public function setupProblem(): ?string
    {
        if (! $this->configured()) {
            return HeaderSignInFailed::NOT_CONFIGURED;
        }

        return $this->proxies === [] ? HeaderSignInFailed::UNTRUSTED_PEER : null;
    }

    /** Whether $given is the shared secret (constant time). */
    public function secretMatches(#[\SensitiveParameter] string $given): bool
    {
        return $this->configured() && hash_equals($this->secret, $given);
    }

    /** Whether $address, the direct peer of the connection, is one of the proxies. */
    public function isProxy(string $address): bool
    {
        return $this->proxies !== [] && filter_var($address, FILTER_VALIDATE_IP) !== false && IpUtils::checkIp($address, $this->proxies);
    }

    /**
     * The namespace of the identities this setup issues: `header:` and the
     * (lower-case) subject header. A subject means something only under the
     * header it came from: after another preset or another subject header the
     * same value may belong to somebody else, so it is another identity, and
     * the people of the old source need a new invitation (task review I2).
     */
    public function providerKey(): string
    {
        return 'header:'.strtolower($this->subjectHeader);
    }

    /**
     * Whether the subject header is one the portal keeps unchanged: the
     * preset's own immutable identifier, not a header the operator picked
     * (which Tesserarr cannot judge).
     */
    public function subjectIsStable(): bool
    {
        return $this->preset->stable && strcasecmp($this->subjectHeader, $this->preset->subject) === 0;
    }

    private static function isAddressOrRange(string $entry): bool
    {
        if ($entry === '') {
            return false;
        }
        $parts = explode('/', $entry, 2);
        $address = $parts[0];
        $bits = $parts[1] ?? null;
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        $max = str_contains($address, ':') ? 128 : 32;

        return preg_match('/\A[0-9]{1,3}\z/', $bits) === 1 && (int) $bits <= $max;
    }

    private static function headerName(mixed $value, string $variable, int $max = 100): ?string
    {
        $name = self::text($value);
        if ($name === '') {
            return null;
        }
        // An HTTP token: letters, digits and the few signs RFC 9110 allows.
        if (preg_match('/\A[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,'.$max.'}\z/', $name) !== 1) {
            throw new HeaderAuthMisconfigured('header_name_invalid', $variable.' is not a valid HTTP header name (at most '.$max.' characters).');
        }

        return $name;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
