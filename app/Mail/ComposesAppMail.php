<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use Symfony\Component\Mime\Email;

/**
 * For every mailable of the application (task 10a), when it is sent:
 *
 * - over the account of the settings page (mailer `tesserarr`), the sender is
 *   that account's address and name (the instance name when none is set);
 * - with a recipient key, the body is encrypted to it (PGP/MIME, RFC 3156).
 *   A key that no longer encrypts (expired or revoked since) fails the mail
 *   instead of sending it in plain text.
 */
trait ComposesAppMail
{
    /** The armored public key of the recipient, or null. */
    abstract protected function recipientKey(): ?string;

    public function build(): void
    {
        /** @var string|null $mailer null until a mailer is chosen: then the default sends */
        $mailer = $this->mailer;
        if (($mailer ?? config('mail.default')) === 'tesserarr') {
            $account = MailAccount::current();
            if ($account->from_address !== null) {
                $this->from($account->from_address, $account->from_name ?: (string) app(SettingsRegistry::class)->value(SettingKey::DisplayName));
            }
        }

        $armored = $this->recipientKey();
        if ($armored !== null) {
            $key = RecipientKey::fromArmored($armored);
            $this->withSymfonyMessage(fn (Email $email) => app(PgpMimeEncrypter::class)->seal($email, $key));
        }
    }
}
