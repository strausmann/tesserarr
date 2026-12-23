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
 *
 * The queue may try a delivery again (the worker of docker/entrypoint.sh
 * runs with --tries=3). Each mail has one Message-ID for the
 * life of its job (made when it is queued, kept in the encrypted payload),
 * so that the JMAP client can ask the account whether an earlier attempt went
 * out (issue 202). A failure that cannot be checked is not tried again
 * (FailWithoutRetry), and one attempt may take less than the worker allows
 * ($timeout above JmapClient::SEND_BUDGET, below the queue's retry_after).
 */
trait ComposesAppMail
{
    /** @var list<int> seconds before the second and the third attempt: time for a server that is still busy with the first */
    public array $backoff = [30, 120];

    /** Seconds the worker lets one attempt run: more than JmapClient::SEND_BUDGET, less than retry_after. */
    public int $timeout = 60;

    /** The part of the Message-ID before the @; made once, when the mail is queued, and the same on every attempt. */
    public ?string $stableMessageId = null;

    /** The armored public key of the recipient, or null. */
    abstract protected function recipientKey(): ?string;

    /** @return list<FailWithoutRetry> */
    public function middleware(): array
    {
        return [new FailWithoutRetry];
    }

    /** The id is fixed before the job is made, so that every attempt of the job carries it. */
    protected function newQueuedJob()
    {
        $this->stableMessageId ??= bin2hex(random_bytes(16));

        return parent::newQueuedJob();
    }

    public function build(): void
    {
        // 128 random bits at the domain of the sender (RFC 5322 §3.6.4); the id says nothing about the recipient or the content.
        $local = $this->stableMessageId ??= bin2hex(random_bytes(16));
        $this->withSymfonyMessage(function (Email $email) use ($local): void {
            $domain = substr(strrchr(($email->getFrom()[0] ?? null)?->getAddress() ?? '', '@') ?: '@', 1);
            $email->getHeaders()->remove('Message-ID');
            $email->getHeaders()->addIdHeader('Message-ID', $local.'@'.(preg_match('/\A[A-Za-z0-9.-]{1,253}\z/', $domain) === 1 ? $domain : 'tesserarr.invalid'));
        });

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
