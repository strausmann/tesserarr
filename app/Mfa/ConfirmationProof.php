<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use Carbon\CarbonImmutable;

/**
 * Proof that the signed-in account confirmed one security change a moment
 * ago with a fresh second factor (Spec, "Bestätigung von Sicherheitsänderungen").
 * It is bound to one account and one action, valid for one use and at most
 * TTL_SECONDS; ConfirmationProofs keeps it in the session, never longer and
 * never for other actions (unlike password.confirm, which opens every
 * protected route for ten minutes).
 */
final readonly class ConfirmationProof
{
    public const TTL_SECONDS = 300;

    public function __construct(
        public ProofKind $kind,
        public int $userId,
        public SecurityAction $action,
        public CarbonImmutable $issuedAt,
        // Random per proof: two proofs of one action in one second stay
        // apart, and the used-up marker (ConfirmationProofs::consume) is per proof.
        public string $nonce = '',
    ) {}

    public function expiresAt(): CarbonImmutable
    {
        return $this->issuedAt->addSeconds(self::TTL_SECONDS);
    }

    public function isValidFor(int $userId, SecurityAction $action, CarbonImmutable $now): bool
    {
        // Not before it was issued either: a proof dated ahead of the clock would last longer than TTL_SECONDS.
        return $this->userId === $userId && $this->action === $action
            && $now->greaterThanOrEqualTo($this->issuedAt) && $now->lessThan($this->expiresAt());
    }

    /** What the session stores beside the fields: an HMAC over them, checked on every use. */
    public function hash(string $key): string
    {
        return hash_hmac('sha256', implode('|', [$this->kind->value, $this->userId, $this->action->value, $this->issuedAt->getTimestamp(), $this->nonce]), $key);
    }

    /** @return array{kind: string, user: int, action: string, issued: int, nonce: string, hash: string} */
    public function toSession(string $key): array
    {
        return [
            'kind' => $this->kind->value,
            'user' => $this->userId,
            'action' => $this->action->value,
            'issued' => $this->issuedAt->getTimestamp(),
            'nonce' => $this->nonce,
            'hash' => $this->hash($key),
        ];
    }

    /** The proof a session entry holds, or null when it is malformed or its hash does not match. */
    public static function fromSession(mixed $entry, string $key): ?self
    {
        if (! is_array($entry) || ! is_string($entry['kind'] ?? null) || ! is_int($entry['user'] ?? null)
            || ! is_string($entry['action'] ?? null) || ! is_int($entry['issued'] ?? null) || ! is_string($entry['nonce'] ?? null) || ! is_string($entry['hash'] ?? null)) {
            return null;
        }
        $kind = ProofKind::tryFrom($entry['kind']);
        $action = SecurityAction::tryFrom($entry['action']);
        if ($kind === null || $action === null) {
            return null;
        }
        $proof = new self($kind, $entry['user'], $action, CarbonImmutable::createFromTimestamp($entry['issued']), $entry['nonce']);

        return hash_equals($proof->hash($key), $entry['hash']) ? $proof : null;
    }
}
