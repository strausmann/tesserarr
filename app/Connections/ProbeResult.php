<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

/**
 * What one probe found (task 19): a state, the version when there was one, how
 * long the answer took, and a class for what went wrong. Nothing of what the
 * other side said is kept: the class is one of a fixed vocabulary (ERROR_CLASSES),
 * the version is checked to look like a version. A result that comes from a
 * satellite goes through fromArray(), which holds it to the same rules.
 */
final readonly class ProbeResult
{
    /** Every class a result may carry. A text outside this list never becomes one. */
    public const ERROR_CLASSES = [
        'unauthorized', 'reauth_required', 'no_key',
        'timeout', 'connect_failed', 'dns_failed', 'refused', 'network_unreachable', 'tls_failed', 'connection_reset',
        'forbidden', 'not_found', 'bad_gateway',
        'bad_response', 'bad_status', 'redirected', 'invalid_address',
        'satellite_failed', 'satellite_timeout', 'satellite_bad_result', 'satellite_unsupported',
    ];

    private const VERSION_PATTERN = '/\A[0-9A-Za-z][0-9A-Za-z.+_~-]{0,39}\z/';

    /** The identifier of a Plex server as Plex writes it: 40 hexadecimal characters. */
    private const MACHINE_IDENTIFIER_PATTERN = '/\A[0-9a-fA-F]{40}\z/';

    public function __construct(
        public ProbeState $state,
        public ?string $version = null,
        public ?int $latencyMs = null,
        public ?string $errorClass = null,
        /**
         * The identifier of the server, when the probe could read one (Plex, authenticated). Not part of the status:
         * toArray() leaves it out, so it is in no `last_status`, no row and no answer of the test endpoint.
         * ConnectionTester::keep() stores it in its own column.
         */
        public ?string $serverIdentity = null,
    ) {}

    public static function ok(string $version, int $latencyMs, mixed $serverIdentity = null): self
    {
        return new self(ProbeState::Ok, $version, $latencyMs, null, is_string($serverIdentity) && self::isMachineIdentifier($serverIdentity) ? $serverIdentity : null);
    }

    /** Whether a text is the identifier of a Plex server. Anything else is dropped, without an error class. */
    public static function isMachineIdentifier(mixed $text): bool
    {
        return is_string($text) && preg_match(self::MACHINE_IDENTIFIER_PATTERN, $text) === 1;
    }

    public static function unauthorized(string $class, ?int $latencyMs = null): self
    {
        return new self(ProbeState::Unauthorized, null, $latencyMs, $class);
    }

    public static function unreachable(string $class): self
    {
        return new self(ProbeState::Unreachable, null, null, $class);
    }

    public static function unexpected(string $class, ?int $latencyMs = null): self
    {
        return new self(ProbeState::Unexpected, null, $latencyMs, $class);
    }

    /** Whether a text is a version as Tesserarr shows one (the services send "4.0.11.2680", "v2.1.7", "1.41.2.9200-c6bbc1b53"). */
    public static function isVersion(mixed $text): bool
    {
        return is_string($text) && preg_match(self::VERSION_PATTERN, $text) === 1;
    }

    /**
     * A result a satellite sent. Anything that is not a state, a version, a
     * number and a class of the vocabulary makes it `unexpected`.
     */
    public static function fromArray(mixed $data): self
    {
        $bad = self::unexpected('satellite_bad_result');
        if (! is_array($data)) {
            return $bad;
        }

        $state = is_string($data['state'] ?? null) ? ProbeState::tryFrom($data['state']) : null;
        $version = $data['version'] ?? null;
        $latency = $data['latency_ms'] ?? null;
        $class = $data['error_class'] ?? null;
        if ($state === null
            || ($version !== null && ! self::isVersion($version))
            || ($latency !== null && (! is_int($latency) || $latency < 0 || $latency > 3_600_000))
            || ($class !== null && (! is_string($class) || ! in_array($class, self::ERROR_CLASSES, true)))
            || ($state === ProbeState::Ok && $version === null)) {
            return $bad;
        }

        return new self($state, $version, $latency, $class);
    }

    /** @return array{state: string, version: string|null, latency_ms: int|null, error_class: string|null} */
    public function toArray(): array
    {
        return ['state' => $this->state->value, 'version' => $this->version, 'latency_ms' => $this->latencyMs, 'error_class' => $this->errorClass];
    }

    public function isOk(): bool
    {
        return $this->state === ProbeState::Ok;
    }
}
