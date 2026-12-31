<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Settings\Settings;
use Illuminate\Support\Facades\DB;

/**
 * What happens to a mail for a recipient without a
 * PGP key (Spec 16.10): send it unencrypted (the default) or withhold it,
 * so the link is passed on another way. Stored as the setting
 * `mail.without_key` (pre-flight K28).
 *
 * An account can be held back (users.mail_held_at, set by a restore, ADR-0034): nothing goes to it unencrypted,
 * whatever the setting says, until it stores a key.
 */
enum WithoutKeyPolicy: string
{
    case SendPlain = 'send_plain';
    case Withhold = 'withhold';

    public const SETTING = 'mail.without_key';

    /** Whether no mail may go to the account unencrypted. */
    public static function heldBack(int $account): bool
    {
        return DB::table('users')->where('id', $account)->whereNotNull('mail_held_at')->whereNull('pgp_public_key')->exists();
    }

    /** What applies to a mail without a key for this account, or for a recipient without one. */
    public static function for(Settings $settings, ?int $account): self
    {
        return $account !== null && self::heldBack($account) ? self::Withhold : self::current($settings);
    }

    /**
     * Whether going on without a key would let any mail out: what a page offers only then. `withhold` holds for
     * every mail (OutgoingMail, ADR-0030), so there only a key helps. MailHoldTest ties this to the mail code.
     */
    public static function releaseHelps(Settings $settings): bool
    {
        return self::current($settings) === self::SendPlain;
    }

    /**
     * The hold of an account as its owner and the operator see it, or null without one.
     *
     * @return array{releasable: bool}|null
     */
    public static function holdOn(Settings $settings, int $account): ?array
    {
        return self::heldBack($account) ? ['releasable' => self::releaseHelps($settings)] : null;
    }

    public static function current(Settings $settings): self
    {
        $value = $settings->get(self::SETTING);

        return is_string($value) ? (self::tryFrom($value) ?? self::SendPlain) : self::SendPlain;
    }
}
