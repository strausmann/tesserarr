<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\InvitationMail;
use App\Mail\MessageIds;
use Illuminate\Support\Facades\Mail;

/*
| The Message-ID of a mail (issue 202) is made without the database: this
| directory runs without one (the GnuPG interoperability job). It is the
| new for every mail that is queued (the attempts of one job keep it, see MailDeliveryTest), 128 random bits at the domain of the
| sender, and different for another mail.
*/

function sentMessageId(InvitationMail $mail): string
{
    Mail::mailer('array')->to('sam@example.invalid')->send($mail);
    $messages = app('mailer')->getSymfonyTransport()->messages();

    return $messages->last()->getOriginalMessage()->getHeaders()->get('Message-ID')->getBodyAsString();
}

it('gives every queued mail its own Message-ID at the domain of the sender, also the same instance queued again', function () {
    config(['mail.from.address' => 'tesserarr@example.org']);
    $mail = new InvitationMail('https://tesserarr.example.org/invitation#EXAMPLE', '2026-12-31', 'Tesserarr');

    $first = sentMessageId($mail);
    $again = sentMessageId($mail);
    $other = sentMessageId(new InvitationMail('https://tesserarr.example.org/invitation#EXAMPLE', '2026-12-31', 'Tesserarr'));

    expect($first)->toMatch('/^<[0-9a-f]{32}@example\.org>$/')
        ->and($again)->not->toBe($first)
        ->and($other)->not->toBe($first)
        ->and($first)->not->toContain('sam')->not->toContain('EXAMPLE');
});

it('writes the domain of the id in lower case, and falls back for a sender without a fit domain', function (?string $sender, string $domain) {
    expect(MessageIds::make('00000001aabbccddeeff00112233', $sender))->toBe('00000001aabbccddeeff00112233@'.$domain);
})->with([
    'upper case' => ['Tesserarr@Example.ORG', 'example.org'],
    'lower case' => ['tesserarr@example.org', 'example.org'],
    'no sender' => [null, MessageIds::FALLBACK_DOMAIN],
    'no domain' => ['tesserarr', MessageIds::FALLBACK_DOMAIN],
    'not a host name' => ['a@b c', MessageIds::FALLBACK_DOMAIN],
]);

it('keeps the time of queueing in the id, and reads it back from the message', function () {
    $local = MessageIds::newLocalPart(1_767_225_600);
    $raw = "From: a@example.org\r\nMessage-ID: <".MessageIds::make($local, 'a@example.org').">\r\nSubject: x\r\n\r\nBody";

    expect($local)->toMatch('/^[0-9a-f]{32}$/')->and(substr($local, 0, 8))->toBe('6955b900')
        ->and(MessageIds::queuedAt($raw))->toBe(1_767_225_600)
        ->and(MessageIds::queuedAt("Subject: x\r\n\r\nBody"))->toBeNull()
        ->and(MessageIds::queuedAt("Message-ID: <abc@example.org>\r\n\r\n"))->toBeNull()
        // An id from the future is not one of ours: the look into the folders would be empty.
        ->and(MessageIds::queuedAt('Message-ID: <'.MessageIds::newLocalPart(time() + 86400)."@example.org>\r\n\r\n"))->toBeNull();
});

it('sends the id of a sender with capital letters in lower case', function () {
    config(['mail.from.address' => 'Tesserarr@Example.ORG']);

    expect(sentMessageId(new InvitationMail('https://tesserarr.example.org/invitation#EXAMPLE', '2026-12-31', 'Tesserarr')))->toMatch('/^<[0-9a-f]{32}@example\.org>$/');
});
