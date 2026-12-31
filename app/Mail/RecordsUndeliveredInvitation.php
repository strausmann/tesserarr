<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Invitations\Invitation;

/**
 * For the mails of an invitation, from their dropped() hook: when the queue gives one up, or it is dropped
 * at the time of sending (ComposesAppMail), the audit log says that this
 * invitation was not delivered, with the reason word. Without it the log would
 * end at "sent by mail". Never an address or a link.
 */
trait RecordsUndeliveredInvitation
{
    public ?int $invitationId = null;

    public function forInvitation(int $invitationId): static
    {
        $this->invitationId = $invitationId;

        return $this;
    }

    /**
     * Whether the invitation this mail carries the link of was revoked, or is gone, since the mail was queued.
     *
     * @phpstan-impure it may be revoked while the mail is being worked on
     */
    private function invitationRevoked(): bool
    {
        if ($this->invitationId === null) {
            return false;
        }
        // The lock waits for a revocation that is being committed.
        $invitation = Invitation::query()->whereKey($this->invitationId)->sharedLock()->first();

        return $invitation === null || $invitation->revoked_at !== null;
    }

    private function recordUndelivered(string $reason): void
    {
        $invitation = $this->invitationId === null ? null : Invitation::query()->find($this->invitationId);
        if ($invitation === null) {
            return;
        }

        app(AuditLogger::class)->record(AuditAction::InvitationMailFailed, Actor::cli('worker'), $invitation, [
            'invitation' => (int) $invitation->getKey(),
            'reason' => $reason,
        ], AuditOutcome::Denied);
    }
}
