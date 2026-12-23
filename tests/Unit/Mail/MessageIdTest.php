<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\InvitationMail;
use Illuminate\Support\Facades\Mail;

/*
| The Message-ID of a mail (issue 202) is made without the database: this
| directory runs without one (the GnuPG interoperability job). It is the
| same on every send of one mailable, 128 random bits at the domain of the
| sender, and different for another mail.
*/

function sentMessageId(InvitationMail $mail): string
{
    Mail::mailer('array')->to('sam@example.invalid')->send($mail);
    $messages = app('mailer')->getSymfonyTransport()->messages();

    return $messages->last()->getOriginalMessage()->getHeaders()->get('Message-ID')->getBodyAsString();
}

it('keeps one Message-ID for every send of a mail, at the domain of the sender', function () {
    config(['mail.from.address' => 'tesserarr@example.org']);
    $mail = new InvitationMail('https://tesserarr.example.org/invitation#EXAMPLE', '2026-12-31', 'Tesserarr');

    $first = sentMessageId($mail);
    $again = sentMessageId($mail);
    $other = sentMessageId(new InvitationMail('https://tesserarr.example.org/invitation#EXAMPLE', '2026-12-31', 'Tesserarr'));

    expect($first)->toMatch('/^<[0-9a-f]{32}@example\.org>$/')
        ->and($again)->toBe($first)
        ->and($other)->not->toBe($first)
        ->and($first)->not->toContain('sam')->not->toContain('EXAMPLE');
});
