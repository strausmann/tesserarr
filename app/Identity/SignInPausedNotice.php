<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Mail\OutgoingMail;
use App\Mail\SignInPausedMail;
use App\Models\User;
use App\Settings\SettingKey;
use App\Settings\SettingsRegistry;
use Carbon\CarbonImmutable;

/**
 * Tells the holder of an account that its password sign-in is paused until
 * the end of the hour window (operator decision, 01.12.2026): the limit of
 * AccountThrottle stays invisible to whoever signs in, the holder learns it.
 *
 * Once per window (AccountThrottle::firstPause()). An audit entry always; a
 * mail when the account has a confirmed address, through the queue (the
 * answer to the sign-in stays the same, so the mail is no oracle), encrypted
 * when the account has a PGP key (task 10a). The mail names the time in the
 * instance's time zone and nothing else: no address, no number of attempts.
 */
final class SignInPausedNotice
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SettingsRegistry $settings,
    ) {}

    public function send(User $user, CarbonImmutable $until): void
    {
        $this->audit->record(AuditAction::SignInPaused, Actor::guest(), $user, ['until' => $until->toIso8601String()]);

        $address = $user->confirmedEmail();
        if ($address === null) {
            return;
        }
        $zone = (string) $this->settings->resolveMany([SettingKey::TimeZone])[SettingKey::TimeZone->value]->value;
        app(OutgoingMail::class)->queue($address, $user->locale, (new SignInPausedMail(
            $user->username,
            $until->setTimezone($zone !== '' ? $zone : 'UTC')->format('H:i'),
            $user->pgp_public_key,
            $user->passkeys()->whereNull('disabled_at')->exists(),
        ))->forAccount($user->id));
    }
}
