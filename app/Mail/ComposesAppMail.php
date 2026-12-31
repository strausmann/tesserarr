<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Audit\AuditAction;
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
    use RecordsMailOutcome;

    /** @var list<int> seconds before the second and the third attempt: time for a server that is still busy with the first */
    public array $backoff = [30, 120];

    /** Seconds the worker lets one attempt run: more than JmapClient::SEND_BUDGET, less than retry_after. */
    public int $timeout = 60;

    /** The whole Message-ID without angle brackets; made each time the mail is queued, and the same on every attempt of that job. */
    public ?string $stableMessageId = null;

    /** The key this attempt seals with, as judged when it is sent (withheldNow); false before that. */
    private string|false|null $keyAtSending = false;

    /** The key was handed over for this mail and is not the account's: it stays, whatever the account stores. */
    public bool $keySupplied = false;

    /** The account this mail is for, or null (an invitee has none). A mail for a removed account is dropped. */
    public ?int $accountId = null;

    public function forAccount(int $accountId): static
    {
        $this->accountId = $accountId;

        return $this;
    }

    public function withSuppliedKey(): static
    {
        $this->keySupplied = true;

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
     * (TranslatesDeliveryFailures::send). What applies now counts, not what applied when it was queued (ADR-0030):
     * a mail to an account is sealed with the key the account has now, or not at all when that one cannot encrypt;
     * without a key, `withhold` and a hold on the account (WithoutKeyPolicy) keep it back. A recipient without an
     * account, and a key handed over for this mail: the mail keeps the key it was queued with, and without a key
     * the setting of now decides.
     *
     * A check of the new key that does not end says nothing about it: the sealing checks again and fails the attempt,
     * which the queue repeats.
     */
    private function withheldNow(): bool
    {
        $this->keyAtSending = $queued = $this->recipientKey();
        $account = $this->accountId === null ? null : User::query()->find($this->accountId);
        if ($queued !== null && ($account === null || $this->keySupplied)) {
            return false;
        }
        try {
            // A key handed over for this mail stays, also when that key is "none": one stored since plays no part.
            $key = $this->keySupplied ? null : $account?->pgp_public_key;
            if ($key !== null) {
                // The key it was queued for is judged by the sealing itself, which fails the mail when it cannot.
                if ($queued === null || trim($key) !== trim($queued)) {
                    RecipientKey::assertUsable($key);
                    $this->keyAtSending = $key;
                }

                return false;
            }
        } catch (InvalidRecipientKey|DecryptException) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws on read)
            return $this->drop('key_unusable');
        }
        if (WithoutKeyPolicy::for(app(Settings::class), $this->accountId) === WithoutKeyPolicy::Withhold) {
            return $this->drop($this->noKeyReason());
        }
        $this->keyAtSending = null;

        return false;
    }

    private function drop(string $reason): bool
    {
        Log::warning('A queued mail was not sent.', ['account' => $this->accountId, 'reason' => $reason]);
        $this->recordOutcome(AuditAction::MailWithheldNoKey, ['reason' => $reason, 'when' => 'sending']);
        $this->dropped($reason);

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

        $armored = $this->keyAtSending === false ? $this->recipientKey() : $this->keyAtSending;
        if ($armored !== null) {
            $this->withSymfonyMessage(fn (Email $email) => app(PgpMimeEncrypter::class)->seal($email, $armored));
        }

        // The last step, after the sealing and before the transport: a mail that was taken back while it was being
        // worked on does not go out. MailQueuePurge leaves such a job to this check.
        $this->withSymfonyMessage(function (): void {
            $reason = $this->noLongerHolds();
            if ($reason !== null) {
                throw new MailWithdrawn($reason);
            }
        });
    }

    public function noLongerHolds(): ?string
    {
        return $this->accountRemoved() ? 'account_removed' : $this->takenBack();
    }

    /** Why the link this mail carries was taken back since it was queued, or null. */
    protected function takenBack(): ?string
    {
        return null;
    }
}
