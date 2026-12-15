<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Setup;

use App\Authorization\Permission;

/**
 * The steps of the setup checklist, in the order the wizard walks them
 * (task 22a). The value is what URLs, the console and the translations call
 * a step.
 *
 * Each step opens or embeds a page that exists anyway, and asks for the
 * permissions of that page: there is no right of the setup of its own.
 */
enum SetupStep: string
{
    case SecondFactor = 'second_factor';
    case Mail = 'mail';
    case Plex = 'plex';
    case Satellite = 'satellite';
    case MediaShare = 'media_share';
    case Syncthing = 'syncthing';
    case Grants = 'grants';
    case FirstInvite = 'first_invite';

    /**
     * Whether the step may be skipped. Mail is optional (invitations can be
     * handed over as a link); Plex is optional in 0.1.0, which only tests the
     * version and lists the libraries (recommended from 0.2.0).
     */
    public function optional(): bool
    {
        return match ($this) {
            self::Mail, self::Plex => true,
            default => false,
        };
    }

    /**
     * What an account needs to do the step, all of it: the permissions of the
     * page the step opens and of what it does there. The second factor is the
     * account's own business and needs none.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::SecondFactor => [],
            self::Mail => [Permission::SettingsManage],
            self::Plex, self::Syncthing => [Permission::ConnectionsView, Permission::ConnectionsManage],
            self::Satellite => [Permission::SatellitesManage],
            self::MediaShare => [Permission::SharesManage],
            self::Grants => [Permission::GrantsManage],
            self::FirstInvite => [Permission::UsersView, Permission::InvitationsCreate],
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $step) => $step->value, self::cases());
    }
}
