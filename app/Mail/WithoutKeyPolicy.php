<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mail;

use App\Settings\Settings;
use Illuminate\Support\Facades\DB;

/**
 * What happens to an invitation or recovery mail for a recipient without a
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
     * What this instance keeps back from an account without a key, a hold aside: what a page says may follow
     * going on without one. `withhold` is asked for invitation and recovery links only (InvitationMailer);
     * a mail code that asks it for more has to say `everything` here (MailHoldTest ties the two).
     *
     * @return 'nothing'|'links'|'everything'
     */
    public static function keptBack(Settings $settings): string
    {
        return self::current($settings) === self::Withhold ? 'links' : 'nothing';
    }

    /**
     * The hold of an account as its owner and the operator see it, or null without one.
     *
     * @return array{kept: string}|null
     */
    public static function holdOn(Settings $settings, int $account): ?array
    {
        return self::heldBack($account) ? ['kept' => self::keptBack($settings)] : null;
    }

    public static function current(Settings $settings): self
    {
        $value = $settings->get(self::SETTING);

        return is_string($value) ? (self::tryFrom($value) ?? self::SendPlain) : self::SendPlain;
    }
}
