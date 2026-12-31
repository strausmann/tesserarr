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
use Throwable;

/**
 * For the mails of an invitation: when the queue gives one up, or it is dropped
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

    /** Called by the queue (SendQueuedMailable::failed). */
    public function failed(Throwable $failure): void
    {
        $this->recordUndelivered(MailFailureReason::of($failure));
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
