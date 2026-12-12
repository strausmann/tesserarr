<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity\Header;

/**
 * The portals Tesserarr knows the header names of (Forward-Auth design,
 * table "Kopfzeilen je Portal"; names as the portals document them). Where a
 * portal sends an immutable identifier the preset names that header as the
 * subject; Authelia, oauth2-proxy and traefik-forward-auth send none, so
 * their subject is a user name or an address, and a rename in the portal
 * means a new identity that needs a new invitation (see the page "Sign-in
 * behind a forward-auth proxy" of the administrator documentation).
 *
 * Cloudflare Access carries the identity in a signed JWT, not in plain
 * headers: not supported here.
 */
final class HeaderPresets
{
    public const DEFAULT = 'pangolin';

    /** @return array<string, HeaderPreset> keyed by preset key, in the order the documentation lists them */
    public static function all(): array
    {
        return [
            'authelia' => new HeaderPreset('authelia', 'Authelia', 'Remote-User', false, 'Remote-Name', 'Remote-Email'),
            'authentik' => new HeaderPreset('authentik', 'Authentik', 'X-authentik-uid', true, 'X-authentik-name', 'X-authentik-email'),
            'oauth2-proxy' => new HeaderPreset('oauth2-proxy', 'oauth2-proxy', 'X-Auth-Request-Preferred-Username', false, null, 'X-Auth-Request-Email'),
            'pangolin' => new HeaderPreset('pangolin', 'Pangolin', 'Remote-User-Id', true, 'Remote-Name', 'Remote-Email'),
            'tinyauth' => new HeaderPreset('tinyauth', 'tinyauth', 'Remote-Sub', true, 'Remote-Name', 'Remote-Email'),
            'traefik-forward-auth' => new HeaderPreset('traefik-forward-auth', 'traefik-forward-auth', 'X-Forwarded-User', false),
        ];
    }

    public static function find(string $key): ?HeaderPreset
    {
        return self::all()[$key] ?? null;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }
}
