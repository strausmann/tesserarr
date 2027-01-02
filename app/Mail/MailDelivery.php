<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

/** What became of the mail of an invitation; the interface and the console say it. */
enum MailDelivery: string
{
    /** No address was given: the link is passed on by hand. */
    case None = 'none';
    /** Queued, encrypted to the recipient's key. */
    case Encrypted = 'encrypted';
    /** Queued without encryption (no key, policy send_plain). */
    case Plain = 'plain';
    /** Not sent: no key and the policy is withhold. The link is shown instead. */
    case Withheld = 'withheld';
    /** Not sent: the account of a recovery invitation has no confirmed address. */
    case NoAddress = 'no_address';
    /** Not sent: the account's stored key no longer encrypts (expired or revoked since). The link is shown instead. */
    case KeyInvalid = 'key_invalid';
    /** Not sent: no account can send mail right now. The link is shown instead. */
    case NoTransport = 'no_transport';
    /** Not sent: the sending account is set up but needs a new sign-in (its grant was refused). The link is shown instead. */
    case ReauthRequired = 'reauth_required';
    /** Not sent: the mail could not be put into the queue. The invitation stands and the link is shown instead. */
    case QueueFailed = 'queue_failed';

    public function sent(): bool
    {
        return $this === self::Encrypted || $this === self::Plain;
    }
}
