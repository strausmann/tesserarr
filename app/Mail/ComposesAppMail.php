<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Models\User;
use App\Settings\SettingKey;
use App\Settings\Settings;
use App\Settings\SettingsRegistry;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;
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

    /** The whole Message-ID without angle brackets; made each time the mail is queued, and the same on every attempt of that job. */
    public ?string $stableMessageId = null;

    /** The key the account has stored since the mail was queued without one (withheldNow). */
    private ?string $keyOfNow = null;

    /** The account this mail is for, or null (an invitee has none). A mail for a removed account is dropped. */
    public ?int $accountId = null;

    public function forAccount(int $accountId): static
    {
        $this->accountId = $accountId;

        return $this;
    }

    public function recipientAccount(): ?int
    {
        return $this->accountId;
    }

    /** The armored public key of the recipient, or null. */
    abstract protected function recipientKey(): ?string;

    public function isEncrypted(): bool
    {
        return $this->recipientKey() !== null;
    }

    /** @return list<FailWithoutRetry> */
    public function middleware(): array
    {
        return [new FailWithoutRetry];
    }

    /** The id is fixed before the job is made, so that every attempt of the job carries it. */
    protected function newQueuedJob()
    {
        // A new job is a new mail: the same instance queued twice is two mails, and the second must not be taken for
        // the first one that was sent already. A job that the queue tries again carries its id in the payload instead.
        $this->stableMessageId = MessageIds::make(MessageIds::newLocalPart(), $this->senderAddress());

        return parent::newQueuedJob();
    }

    /** The address the mail goes out from, as build() will set it: what the domain of its Message-ID is taken from. */
    private function senderAddress(): ?string
    {
        /** @var string|null $mailer null until a mailer is chosen: then the default sends */
        $mailer = $this->mailer;
        if (($mailer ?? config('mail.default')) === 'tesserarr') {
            $address = MailAccount::current()->from_address;
            if ($address !== null) {
                return $address;
            }
        }

        $configured = config('mail.from.address');

        return is_string($configured) ? $configured : null;
    }

    /**
     * Whether this mail may not go out any more, decided where every mail goes out, queued or at once
     * (TranslatesDeliveryFailures::send). A mail queued without a key is judged by what applies now (ADR-0030):
     * an account that has a key by now gets it encrypted to that one or not at all; without a key, `withhold` and a
     * hold on the account (WithoutKeyPolicy) keep it back. A recipient without an account: the setting of now.
     *
     * @throws KeyCheckFailed when the key of now could not be checked: the mail is tried again
     */
    private function withheldNow(): bool
    {
        $this->keyOfNow = null;
        if ($this->recipientKey() !== null) {
            return false;
        }
        $account = $this->accountId === null ? null : User::query()->find($this->accountId);
        $reason = null;
        try {
            $key = $account?->pgp_public_key;
            if ($key !== null) {
                RecipientKey::assertUsable($key);
                $this->keyOfNow = $key;

                return false;
            }
        } catch (InvalidRecipientKey|DecryptException) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws on read)
            $reason = 'key_unusable';
        }
        if ($reason === null) {
            if (WithoutKeyPolicy::for(app(Settings::class), $this->accountId) !== WithoutKeyPolicy::Withhold) {
                return false;
            }
            $reason = 'withhold';
        }
        Log::warning('A mail queued without a PGP key was not sent.', ['account' => $this->accountId, 'reason' => $reason]);
        app(AuditLogger::class)->record(AuditAction::MailWithheldNoKey, Actor::console(), $account, ['reason' => $reason, 'when' => 'sending']);

        return true;
    }

    public function build(): void
    {
        // The id says nothing about the recipient or the content (MessageIds).
        // The whole id, domain included, is fixed when the mail is queued: a sender that changes between two attempts
        // must not change what the retry looks for.
        $id = $this->stableMessageId ??= MessageIds::make(MessageIds::newLocalPart(), $this->senderAddress());
        $this->withSymfonyMessage(function (Email $email) use ($id): void {
            $email->getHeaders()->remove('Message-ID');
            $email->getHeaders()->addIdHeader('Message-ID', $id);
        });

        /** @var string|null $mailer null until a mailer is chosen: then the default sends */
        $mailer = $this->mailer;
        if (($mailer ?? config('mail.default')) === 'tesserarr') {
            $account = MailAccount::current();
            if ($account->from_address !== null) {
                $this->from($account->from_address, $account->from_name ?: (string) app(SettingsRegistry::class)->value(SettingKey::DisplayName));
            }
        }

        $armored = $this->recipientKey() ?? $this->keyOfNow;
        if ($armored !== null) {
            $this->withSymfonyMessage(fn (Email $email) => app(PgpMimeEncrypter::class)->seal($email, $armored));
        }
    }
}
