<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\InvalidRecipientKey;
use App\Mail\MailDeliveryFailed;
use App\Mail\InvitationMail;
use App\Mail\PgpMimeEncrypter;
use App\Mail\RecipientKey;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Tests\Support\Mail\TestKeys;

/*
| PGP/MIME (RFC 3156) for invitation mail (task 10a). The keys are made in the
| test (php-privacy); the interoperability case asks GnuPG itself, because the
| point is that the recipient's mail program can decrypt, not this library.
*/

const PGP_TEST_URL = 'https://tesserarr.example.org/invite#EXAMPLE_invitation_token_pgp_0000000000000000';

/** The text of a mail with the transfer encoding undone, so a search finds what a reader would see. */
function readable(Email|string $mail): string
{
    return quoted_printable_decode(is_string($mail) ? $mail : $mail->toString());
}

/** The invitation mail as the mailer sends it (array transport), encrypted to $armored when given. */
function sendInvitationTo(?string $armored): Email
{
    config(['mail.default' => 'array']);
    Mail::to('sam@example.invalid')->sendNow(new InvitationMail(PGP_TEST_URL, '2026-12-08 10:00 UTC', 'Media NAS', $armored));

    $sent = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->last();
    $email = $sent?->getOriginalMessage();
    expect($email)->toBeInstanceOf(Email::class);

    return $email;
}

it('encrypts an invitation as pgp/mime that the test key decrypts', function () {
    [$public, $private] = TestKeys::pair();

    $mail = sendInvitationTo($public);

    expect($mail->toString())->toContain('Content-Type: multipart/encrypted')->toContain('protocol="application/pgp-encrypted"');
    expect(readable(TestKeys::decrypt($private, $mail)))->toContain(PGP_TEST_URL)->toContain('Media NAS');
    expect(readable($mail))->not->toContain(PGP_TEST_URL)->not->toContain('EXAMPLE_invitation_token_pgp');
});

it('keeps the subject readable and sends the invitation in plain text without a key', function () {
    [$public] = TestKeys::pair();

    expect(sendInvitationTo($public)->getSubject())->toContain('Media NAS');
    expect(readable(sendInvitationTo(null)))->toContain(PGP_TEST_URL)->not->toContain('multipart/encrypted');
});

it('builds a pgp/mime structure exactly as in RFC 3156 section 4', function () {
    [$public] = TestKeys::pair();
    $plain = (new Email)->from('tesserarr@example.invalid')->to('sam@example.invalid')->subject('Invitation')->text('Open '.PGP_TEST_URL);

    $mail = app(PgpMimeEncrypter::class)->encrypt($plain, RecipientKey::fromArmored($public));
    $body = $mail->getBody();

    expect($body)->toBeInstanceOf(AbstractMultipartPart::class);
    $type = $body->getPreparedHeaders()->get('Content-Type');
    expect($type?->getBodyAsString())->toStartWith('multipart/encrypted')
        ->and($type?->getParameter('protocol'))->toBe('application/pgp-encrypted');

    /** @var AbstractMultipartPart $body */
    $parts = $body->getParts();
    expect($parts)->toHaveCount(2)
        ->and($parts[0]->getMediaType().'/'.$parts[0]->getMediaSubtype())->toBe('application/pgp-encrypted')
        ->and(trim($parts[0]->bodyToString()))->toBe('Version: 1')
        ->and($parts[1]->getMediaType().'/'.$parts[1]->getMediaSubtype())->toBe('application/octet-stream')
        ->and($parts[1]->bodyToString())->toStartWith('-----BEGIN PGP MESSAGE-----')
        ->and(trim($parts[1]->bodyToString()))->toEndWith('-----END PGP MESSAGE-----');

    // The encrypted entity is a whole MIME part, with its own Content-Type (RFC 3156 §4).
    [, $private] = TestKeys::pair();
    expect(TestKeys::decrypt($private, $mail))->toStartWith('Content-Type: text/plain');
    // The original is left alone.
    expect(readable($plain))->toContain(PGP_TEST_URL);
});

it('rejects a public key without an encryption subkey, expired or revoked', function (string $kind, string $reason) {
    [$public] = TestKeys::pair($kind);

    expect(fn () => RecipientKey::fromArmored($public))->toThrow(function (InvalidRecipientKey $e) use ($reason) {
        expect($e->reason)->toBe($reason)->and($e->getMessage())->not->toContain('example.invalid');
    });
})->with([
    'no encryption subkey' => ['sign-only', 'no_encryption_key'],
    'expired' => ['expired', 'expired'],
    'revoked' => ['revoked', 'revoked'],
]);

it('rejects a private key, two keys, garbage and an oversized block', function () {
    [$public] = TestKeys::pair();
    [$other] = TestKeys::pair('sign-only');
    [, $private] = TestKeys::pair();

    $reason = function (string $armored): string {
        try {
            RecipientKey::fromArmored($armored);
        } catch (InvalidRecipientKey $e) {
            return $e->reason;
        }

        return 'accepted';
    };

    expect($reason($private->armor()))->toBe('private_key')
        ->and($reason($public."\n".$other))->toBe('multiple_keys')
        ->and($reason("-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nnot a key\n-----END PGP PUBLIC KEY BLOCK-----"))->toBe('unreadable')
        ->and($reason('hello'))->toBe('unreadable')
        ->and($reason(str_repeat('A', RecipientKey::MAX_BYTES + 1)))->toBe('too_large')
        ->and($reason($public))->toBe('accepted');
});

it('names a usable key by its fingerprint and hides the key in dumps', function () {
    [$public] = TestKeys::pair();
    $key = RecipientKey::fromArmored($public);

    expect($key->fingerprint)->toMatch('/\A[0-9A-F]{40}\z/')
        ->and(print_r($key, true))->not->toContain('BEGIN PGP');
});

it('fails the mail instead of sending plain text when the key no longer encrypts', function () {
    [$expired] = TestKeys::pair('expired');
    Event::fake([MessageSent::class]);

    expect(fn () => sendInvitationTo($expired))->toThrow(fn (MailDeliveryFailed $failed) => expect($failed->reason)->toBe('key_expired')->and($failed->retry)->toBeFalse());
    Event::assertNotDispatched(MessageSent::class);
});

// Interop (Nachprüfung P3): GnuPG, not this library, has to read the message.
it('produces a message that GnuPG decrypts with a v4 key generated by gpg', function () {
    if (! TestKeys::gpgAvailable()) {
        if (getenv('TESSERARR_REQUIRE_GNUPG') === '1') {
            $this->fail('gpg is missing, but TESSERARR_REQUIRE_GNUPG=1 requires the interoperability check.');
        }
        $this->markTestSkipped('gpg is not installed; the GnuPG job of the CI runs this test in the test stage of the image.');
    }

    $key = TestKeys::gpgKey();
    $mail = sendInvitationTo($key['public']);

    expect(readable(TestKeys::gpgDecrypt($key['home'], $mail)))->toContain(PGP_TEST_URL);
})->group('gnupg');
