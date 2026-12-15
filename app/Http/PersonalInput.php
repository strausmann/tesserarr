<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http;

/**
 * Request fields that are never flashed into the session after a failed
 * validation (bootstrap/app.php): secrets, addresses and the PGP key, the
 * token of a confirmation link, and one-time codes (TOTP, recovery). A form
 * that shows such a field again after an error keeps the value in the
 * browser instead.
 */
final class PersonalInput
{
    public const FIELDS = [
        'current_password',
        'password',
        'password_confirmation',
        'email',
        'pending_email',
        'pgp_public_key',
        'login',
        'token',
        'code',
        'recovery_code',
        // Mail settings (task 10a): a bearer token or an app password of the
        // sending account, its sender address, and its user names (often an
        // address; named apart from `username`, which the sign-in forms show again).
        'secret',
        'from_address',
        'smtp_username',
        'jmap_username',
        // A search of the audit log may be an address.
        'q',
        // The client secret of an OIDC provider (task 13, Codex review).
        'client_secret',
        // A connection to Sonarr, Radarr, Prowlarr, Syncthing or Plex (task 19): its key, and its address,
        // which somebody may have typed with the key in it (http://user:key@host).
        'api_key',
        'base_url',
        // Its external address (task 22c): the same kind of text, typed by the same people.
        'external_url',
    ];
}
