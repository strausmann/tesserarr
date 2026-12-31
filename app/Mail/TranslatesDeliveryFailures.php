<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\SentMessage;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * For every mailable of the application: a failure of the transport leaves
 * send() as MailDeliveryFailed, without the recipient, before it reaches the
 * queue and failed_jobs.exception (task 8a).
 */
trait TranslatesDeliveryFailures
{
    /**
     * @param  MailFactory|Mailer  $mailer
     */
    public function send($mailer): ?SentMessage
    {
        try {
            if ($this->withheldNow()) {
                return null;
            }

            $sent = parent::send($mailer);
            if ($sent !== null) {
                $this->recordSent();
            }

            return $sent;
        } catch (MailWithdrawn $withdrawn) { // @phpstan-ignore catch.neverThrown (thrown by the callback build() registers)
            $this->withdrawn($withdrawn->reason);

            return null;
        } catch (TransportExceptionInterface $e) {
            throw MailDeliveryFailed::from($e);
        } catch (KeyCheckFailed) {
            // Nothing is known about the key (a busy host, a killed process): the queue tries again, a few times. The
            // mail has not gone out, and never goes out in plain text.
            throw new MailDeliveryFailed(KeyCheckFailed::class.':key_check', retry: true, reason: 'key_check');
        } catch (InvalidRecipientKey $invalid) {
            // The key expired or was revoked since the mail was queued: it is not sent in plain text, and no later
            // attempt can do better. Counted like every mail that stopped (WorkerCheck).
            throw new MailDeliveryFailed($invalid::class.':key_'.$invalid->reason, retry: false, reason: 'key_'.$invalid->reason);
        }
    }
}
