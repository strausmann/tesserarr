<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Invitations;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Authorization\RoleGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * The one-time code of the first run (Spec 9.1, operator decision of
 * 26.11.2026): while no active operator exists, whoever holds the code
 * becomes the first operator by redeeming it like an invitation (reserve,
 * then complete with a password or a passkey).
 *
 * The code is an invitation of kind `setup`: 32 random bytes, base64url,
 * only its SHA-256 stored, valid for VALID_HOURS. A new code revokes the
 * older ones, so exactly one is valid. Once an operator exists the open
 * codes are revoked and no new one is made.
 */
final class SetupCode
{
    public const VALID_HOURS = 24;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly RoleGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /** Is the first run still open (no active operator)? */
    public function isOpen(): bool
    {
        return $this->guard->activeOperators() === 0;
    }

    /**
     * A new code, the older ones revoked; null once an operator exists
     * (then the open codes are revoked as well).
     */
    public function issue(Actor $by): ?string
    {
        return $this->db->transaction(function () use ($by): ?string {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', [RoleGuard::OPERATORS_LOCK]);
            $this->revokeOpen();
            if (! $this->isOpen()) {
                return null;
            }

            $plain = InvitationService::newToken();
            $invitation = new Invitation;
            $invitation->forceFill([
                'token_hash' => Invitation::hashOf($plain),
                'kind' => InvitationKind::Setup,
                'created_by_actor' => ['type' => $by->type, 'id' => $by->id, 'label' => $by->label],
                'expires_at' => CarbonImmutable::now()->addHours(self::VALID_HOURS),
            ])->save();
            $this->audit->record(AuditAction::InvitationIssued, $by, $invitation, [
                'kind' => InvitationKind::Setup->value,
                'invitation' => (int) $invitation->getKey(),
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ]);

            return $plain;
        }, 3);
    }

    /** Revokes every open setup code; the number revoked. */
    public function revokeOpen(): int
    {
        return $this->db->table('invitations')->where('kind', InvitationKind::Setup->value)
            ->whereNull('redeemed_at')->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);
    }
}
