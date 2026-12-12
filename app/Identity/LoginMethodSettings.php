<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Identity\Oidc\OidcProvider;
use App\Mfa\UpstreamMfaTrust;
use App\Privacy\AccountEmailPolicy;
use App\Settings\Settings;

/**
 * Which sign-in methods the operator switched on, and how far a method's own
 * second factor counts (Spec 9.2, 9.3). Read from app_settings on every call
 * (no cached copy: a worker serves many requests, K28).
 *
 * - `login.<method>.enabled`: password and passkey are on until switched
 *   off; OIDC, Plex and the header are off until their tasks (13 to 15) let
 *   an operator configure them.
 * - `login.<method>.mfa_trust` for Plex and the header; for OIDC the column
 *   `oidc_providers.mfa_trust` of the provider that signed in (K24, task 13):
 *   UpstreamMfaTrust, default RequireOwnFactor.
 * - The account address may be entered only when the operator allows it
 *   (`email.allowed`, AccountEmailPolicy).
 */
final class LoginMethodSettings
{
    public function __construct(private readonly Settings $settings) {}

    public function enabled(LoginMethod $method): bool
    {
        $value = $this->settings->get(self::key($method));

        return is_bool($value) ? $value : self::defaultEnabled($method);
    }

    public function emailAllowed(): bool
    {
        return $this->settings->get(AccountEmailPolicy::SETTING) === true;
    }

    public function mfaTrust(LoginMethod $method, ?string $providerKey = null): UpstreamMfaTrust
    {
        if ($method === LoginMethod::Oidc) {
            // Per provider (K24): the provider that signed this session in,
            // named by its id (`oidc:<id>`). Anything else, a removed provider
            // included, gets the default.
            $id = $providerKey === null ? null : OidcProvider::idOf($providerKey);
            $trust = $id === null ? null : OidcProvider::query()->whereKey($id)->toBase()->value('mfa_trust');

            return is_string($trust) ? (UpstreamMfaTrust::tryFrom($trust) ?? UpstreamMfaTrust::DEFAULT) : UpstreamMfaTrust::DEFAULT;
        }
        $value = $this->settings->get('login.'.$method->value.'.mfa_trust');
        $trust = is_string($value) ? (UpstreamMfaTrust::tryFrom($value) ?? UpstreamMfaTrust::DEFAULT) : UpstreamMfaTrust::DEFAULT;

        // "Trust if proven" needs `amr` of an ID token (Spec 9.3): never for Plex or the header.
        return in_array($trust, UpstreamMfaTrust::availableFor($method), true) ? $trust : UpstreamMfaTrust::DEFAULT;
    }

    public static function key(LoginMethod $method): string
    {
        return 'login.'.$method->value.'.enabled';
    }

    private static function defaultEnabled(LoginMethod $method): bool
    {
        return in_array($method, [LoginMethod::Password, LoginMethod::Passkey], true);
    }
}
