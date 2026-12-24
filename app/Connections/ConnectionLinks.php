<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Connections;

use App\Authorization\Permission;
use App\Connections\Plex\PlexWebLink;
use App\Models\User;

/**
 * The one place that decides who gets a link into a service (task 22c). Every output that carries the address
 * where an operator opens Sonarr, Radarr, Prowlarr, Syncthing or Plex asks here, and nowhere else: a page, an
 * answer, a prop. The answer is the same for all of them, so a new page cannot forget half of the rule.
 *
 * - Only an account with `connections.view` gets the address; for everybody else it is `null`, not an empty text.
 *   Seeing the status page (`status.view`) or setting up (`settings.manage`) does not count.
 * - A Plex without an address of its own opens Plex Web (`app.plex.tv`), which holds nothing of this installation.
 * - What is stored is read as an address again before it is given out, so a value that got into the table by
 *   another way than the form (`javascript:`) is no link.
 *
 * The connection model hides the address and the identifier of a server (`#[Hidden]`), and no page hands a model
 * through: this class is the second line, the first one is that the text is not in the model's own array form.
 */
final class ConnectionLinks
{
    public static function canOpen(User $viewer): bool
    {
        return $viewer->can(Permission::ConnectionsView->value);
    }

    /** The link "Open" of a connection for this viewer: its external address, or Plex Web for a Plex without one. */
    public static function forViewer(User $viewer, Connection $connection): ?string
    {
        return self::canOpen($viewer) ? self::openUrl($connection) : null;
    }

    /**
     * The same link without asking for the permission: for a list that has asked `canOpen()` once for the viewer, so
     * the question is not repeated (and not answered with a query) for every row. Never call it for somebody
     * who may not open.
     */
    public static function openUrl(Connection $connection): ?string
    {
        return self::stored($connection) ?? ($connection->kind === ConnectionKind::Plex ? PlexWebLink::home() : null);
    }

    /** The external address as stored, for the form that edits it. No fallback: an empty field stays empty. */
    public static function storedFor(User $viewer, Connection $connection): ?string
    {
        return self::canOpen($viewer) ? self::stored($connection) : null;
    }

    private static function stored(Connection $connection): ?string
    {
        $stored = $connection->external_url;
        if ($stored === null || $stored === '') {
            return null;
        }
        try {
            return ExternalAddress::parse($stored);
        } catch (InvalidExternalAddress) {
            return null;
        }
    }
}
