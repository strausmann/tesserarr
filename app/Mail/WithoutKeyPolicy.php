<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Settings\Settings;

/**
 * What happens to an invitation or recovery mail for a recipient without a
 * PGP key (Spec 16.10): send it unencrypted (the default) or withhold it,
 * so the link is passed on another way. Stored as the setting
 * `mail.without_key` (pre-flight K28).
 */
enum WithoutKeyPolicy: string
{
    case SendPlain = 'send_plain';
    case Withhold = 'withhold';

    public const SETTING = 'mail.without_key';

    public static function current(Settings $settings): self
    {
        $value = $settings->get(self::SETTING);

        return is_string($value) ? (self::tryFrom($value) ?? self::SendPlain) : self::SendPlain;
    }
}
