<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

/** How much EndAccess ended. */
final readonly class EndedAccess
{
    public function __construct(
        public int $sessions,
        public int $invitations,
        public int $confirmationLinks,
        public int $requests,
        public int $mails,
    ) {}

    /** @return array<string, int> for the audit log */
    public function toContext(): array
    {
        return [
            'sessions_ended' => $this->sessions,
            'invitations_revoked' => $this->invitations,
            'links_voided' => $this->confirmationLinks,
            'requests_dropped' => $this->requests,
            'mails_discarded' => $this->mails,
        ];
    }

    public function summary(): string
    {
        return sprintf(
            '%d session(s), %d open invitation(s), %d confirmation link(s), %d pending request(s), %d waiting mail(s).',
            $this->sessions,
            $this->invitations,
            $this->confirmationLinks,
            $this->requests,
            $this->mails,
        );
    }
}
