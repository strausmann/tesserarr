<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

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
 * - `login.<method>.mfa_trust`, for OIDC per provider
 *   `login.oidc.<provider>.mfa_trust` (K24): UpstreamMfaTrust, default
 *   RequireOwnFactor.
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

    /** @return array<string, bool> keyed by LoginMethod value */
    public function all(): array
    {
        $stored = $this->settings->many(array_map(self::key(...), LoginMethod::cases()));
        $all = [];
        foreach (LoginMethod::cases() as $method) {
            $value = $stored[self::key($method)] ?? null;
            $all[$method->value] = is_bool($value) ? $value : self::defaultEnabled($method);
        }

        return $all;
    }

    public function emailAllowed(): bool
    {
        return $this->settings->get(AccountEmailPolicy::SETTING) === true;
    }

    public function mfaTrust(LoginMethod $method, ?string $providerKey = null): UpstreamMfaTrust
    {
        $key = $method === LoginMethod::Oidc && $providerKey !== null
            ? 'login.oidc.'.self::slug($providerKey).'.mfa_trust'
            : 'login.'.$method->value.'.mfa_trust';
        $value = $this->settings->get($key);

        return is_string($value) ? (UpstreamMfaTrust::tryFrom($value) ?? UpstreamMfaTrust::DEFAULT) : UpstreamMfaTrust::DEFAULT;
    }

    public static function key(LoginMethod $method): string
    {
        return 'login.'.$method->value.'.enabled';
    }

    private static function defaultEnabled(LoginMethod $method): bool
    {
        return in_array($method, [LoginMethod::Password, LoginMethod::Passkey], true);
    }

    /** A provider key as one segment of a setting key (lower case, a-z0-9_). */
    private static function slug(string $providerKey): string
    {
        $slug = preg_replace('/[^a-z0-9_]+/', '_', strtolower($providerKey)) ?? '';
        $slug = ltrim($slug, '_0123456789');

        return $slug === '' ? 'provider' : $slug;
    }
}
