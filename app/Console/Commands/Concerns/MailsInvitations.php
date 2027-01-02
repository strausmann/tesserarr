<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Mail\MailDelivery;

/**
 * What the invitation commands say about the mail of an invitation (task
 * 10a). The address is never printed.
 */
trait MailsInvitations
{
    private function reportDelivery(MailDelivery $delivery, string $passOn = 'The link is shown only now. Pass it on in a way you trust.'): void
    {
        match ($delivery) {
            MailDelivery::Encrypted => $this->comment('The link was queued for mail, PGP/MIME encrypted.'),
            MailDelivery::Plain => $this->comment('The link was queued for mail, not encrypted (the recipient has no key).'),
            MailDelivery::Withheld => $this->warn('No mail was sent: the recipient has no PGP key and mail without one is withheld. '.$passOn),
            MailDelivery::NoAddress => $this->warn('No mail was sent: the account has no confirmed address. '.$passOn),
            MailDelivery::KeyInvalid => $this->warn('No mail was sent: the PGP key of the account no longer encrypts (expired or revoked). '.$passOn),
            MailDelivery::NoTransport => $this->warn('No mail was sent: no mail account is set up. '.$passOn),
            MailDelivery::ReauthRequired => $this->warn('No mail was sent: the mail account needs a new sign-in (Settings → Mail). '.$passOn),
            MailDelivery::QueueFailed => $this->warn('No mail was sent: it could not be queued. '.$passOn),
            MailDelivery::None => $this->comment($passOn),
        };
    }
}
