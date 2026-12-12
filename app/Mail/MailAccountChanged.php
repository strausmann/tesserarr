<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use Strausmann\JmapClient\Exceptions\JmapException;

/**
 * The sending account was replaced (another server, client or sign-in) or
 * removed after a mail read it: the tokens stored now belong to the new
 * account and are never used for, or sent to, the old one. The mail fails
 * and its retry reads the account again.
 */
final class MailAccountChanged extends JmapException
{
    public function __construct()
    {
        parent::__construct('account_changed', 'The mail account changed while the mail was being sent (account_changed).');
    }
}
