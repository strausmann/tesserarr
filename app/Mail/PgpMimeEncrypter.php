<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use SensitiveParameter;
use Symfony\Component\Mime\Email;

/**
 * PGP/MIME after RFC 3156 (https://www.rfc-editor.org/rfc/rfc3156): the body
 * of the mail, as a complete MIME entity with its own headers, is encrypted
 * to the recipient's key (a literal message, KeyWork) and replaces
 * the body:
 *
 *   multipart/encrypted; protocol="application/pgp-encrypted"
 *     application/pgp-encrypted    Version: 1
 *     application/octet-stream     -----BEGIN PGP MESSAGE----- …
 *
 * The subject and the other headers stay readable (RFC 3156 encrypts the
 * body only); everything in the body, an invitation link included, exists
 * only encrypted. The output uses SEIPD v1 unless the key announces v2
 * support, which GnuPG 2.4 keys do not (checked by the interop test).
 */
final class PgpMimeEncrypter
{
    public function __construct(private readonly KeyCheck $check) {}

    /** A copy of $email whose body is encrypted to $key. */
    public function encrypt(Email $email, RecipientKey $key): Email
    {
        $copy = clone $email;
        $this->seal($copy, $key->armored);

        return $copy;
    }

    /**
     * Encrypts the body of $email in place (for Mailable::withSymfonyMessage), to a key as it is stored. The key is
     * checked and the body encrypted in one run of KeyCheck; a failure sends nothing.
     *
     * @throws InvalidRecipientKey
     * @throws KeyCheckFailed
     */
    public function seal(Email $email, #[SensitiveParameter] string $armored): void
    {
        $armored = trim(str_replace("\r\n", "\n", $armored));
        PublicKeyPackets::assert($armored);
        $sealed = $this->check->seal($armored, $email->getBody()->toString());

        $email->text(null)->html(null);
        $email->setBody(PgpMimePart::encrypted(PgpMimePart::control(), PgpMimePart::payload($sealed)));
    }
}
