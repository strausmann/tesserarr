<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use SensitiveParameter;

/**
 * One redemption in progress (task 11): the invitation is held for this
 * session until $until while the person chooses a first factor. The secret
 * stays in the session; the invitation row holds its SHA-256
 * (reservation_hash). $accountId is the account the factor will belong to:
 * the key reserved for a new account (reserved_user_id, task 11 S2) or the
 * account of a recovery invitation.
 */
final readonly class Reservation
{
    private const SESSION = 'invitation.reservations.';

    public function __construct(
        public int $invitationId,
        public InvitationKind $kind,
        public string $tokenHash,
        #[SensitiveParameter] public string $secret,
        public ?int $accountId,
        public CarbonImmutable $until,
        public ?string $username = null,
    ) {}

    public function hash(): string
    {
        return hash('sha256', $this->secret);
    }

    public function withUsername(string $username): self
    {
        return new self($this->invitationId, $this->kind, $this->tokenHash, $this->secret, $this->accountId, $this->until, $username);
    }

    public function store(Session $session): void
    {
        $session->put(self::SESSION.$this->invitationId, [
            'kind' => $this->kind->value,
            'token_hash' => $this->tokenHash,
            'secret' => $this->secret,
            'account' => $this->accountId,
            'until' => $this->until->getTimestamp(),
            'username' => $this->username,
        ]);
    }

    /** The reservation this session holds for the invitation, as the session remembers it (not checked against the row). */
    public static function inSession(Session $session, int $invitationId): ?self
    {
        $entry = $session->get(self::SESSION.$invitationId);
        if (! is_array($entry) || ! is_string($entry['token_hash'] ?? null) || ! is_string($entry['secret'] ?? null)
            || ! is_int($entry['until'] ?? null) || ! is_string($entry['kind'] ?? null)) {
            return null;
        }
        $kind = InvitationKind::tryFrom($entry['kind']);
        if ($kind === null) {
            return null;
        }

        return new self(
            $invitationId,
            $kind,
            $entry['token_hash'],
            $entry['secret'],
            is_int($entry['account'] ?? null) ? $entry['account'] : null,
            CarbonImmutable::createFromTimestamp($entry['until']),
            is_string($entry['username'] ?? null) ? $entry['username'] : null,
        );
    }

    public static function forget(Session $session, int $invitationId): void
    {
        $session->forget(self::SESSION.$invitationId);
    }
}
