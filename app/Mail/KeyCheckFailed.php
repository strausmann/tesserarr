<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use RuntimeException;

/**
 * The check of a public key did not come to an end: it ran out of time or memory, a signal ended it, it did not
 * start, too many ran already ($busy), or one of the signed-in account runs already ($running). This says nothing
 * certain about the key. A mail that is being sent is
 * tried again (TranslatesDeliveryFailures); a key that is being handed in is refused.
 */
final class KeyCheckFailed extends RuntimeException
{
    public function __construct(public readonly bool $busy = false, public readonly bool $running = false)
    {
        parent::__construct($busy ? 'Too many public key checks are running.' : 'The check of a public key did not come to an end.');
    }
}
