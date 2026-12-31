<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\Mail;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Mail\RecoveryLinkIssuedMail;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Mockery;

/** Under Mail::fake(): the notice about a recovery link is queued with the link, and the worker does not send it. */
final class WithheldNotice
{
    public static function assert(string $reason): void
    {
        $mail = Mail::queued(RecoveryLinkIssuedMail::class)->sole();

        // A mailer that must not be asked for anything.
        expect($mail->send(Mockery::mock(Mailer::class)))->toBeNull()
            ->and(AuditEntry::query()->where('action', AuditAction::MailWithheldNoKey->value)->latest('id')->first()?->context)
            ->toMatchArray(['kind' => 'recovery_link_issued', 'reason' => $reason]);
    }
}
