<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Authorization\Permission;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Models\User;
use App\Settings\SettingsRegistry;

/**
 * Who needs a second factor, and when a session has one (Spec 9.3).
 *
 * - requiredInSession(): an account that has a factor of its own is asked for
 *   it in every session, mandatory or not (ADR-0029).
 * - requiredFor(): whether the account must have one. The operator's switch "a second factor for everybody"
 *   (`mfa.required` in app_settings, K28), or the account holds at least one
 *   administrative permission (Permission::administrative()). There is no
 *   branch of its own for the role `operator`: that role holds every
 *   administrative permission and is covered by the rule; a second branch
 *   would hide a mistake in this one (the counter-test removes the
 *   administrative branch and a custom role with one such permission must
 *   fail).
 * - isSatisfied(): a passkey sign-in with user verification, or a second
 *   factor proven in this session, or the trust rule of the sign-in method
 *   (UpstreamMfaTrust; only for the upstream methods OIDC, Plex and header,
 *   and "trust if proven" only for OIDC, whose ID token carries `amr`). That
 *   trust never counts for an account with administrative permissions: it
 *   needs a second factor of its own, whatever the setting says.
 */
final class MfaPolicy
{
    public const SETTING = 'mfa.required';

    public function __construct(
        private readonly SettingsRegistry $settings,
        private readonly LoginMethodSettings $methods,
    ) {}

    public function requiredFor(User $user): bool
    {
        if ($this->requiredForEverybody()) {
            return true;
        }

        return $this->holdsAdministrativePermission($user);
    }

    public function holdsAdministrativePermission(User $user): bool
    {
        return array_intersect(
            array_map(fn (Permission $p) => $p->value, Permission::administrative()),
            array_map(fn (Permission $p) => $p->value, $user->grantedPermissions()),
        ) !== [];
    }

    public function requiredForEverybody(): bool
    {
        // Read with the general settings, one query per request (SettingsRegistry::PER_REQUEST).
        return $this->settings->stored(self::SETTING) === true;
    }

    /**
     * Whether this session needs a second factor: the account has one of its
     * own (hasSecondFactor), it needs one (requiredFor), or it signed in
     * through an auto-linked identity whose account has not proven its own
     * factor since (task 13).
     *
     * An own factor counts for every sign-in in every session, whether or not
     * anything makes it mandatory (ADR-0029). This is the one place that
     * decides it; no sign-in path checks it again.
     */
    public function requiredInSession(User $user, ?SessionAuthContext $context): bool
    {
        return ($context !== null && $context->userId === (int) $user->getKey() && $context->pendingIdentityId !== null)
            || $this->hasSecondFactor($user)
            || $this->requiredFor($user);
    }

    public function isSatisfied(User $user, ?SessionAuthContext $context): bool
    {
        if ($context === null || $context->userId !== (int) $user->getKey()) {
            return false;
        }
        if ($context->pendingIdentityId !== null) {
            // The first sign-ins through an auto-linked identity: the own factor, nothing else.
            return $context->secondFactorAt !== null;
        }
        if ($context->method === LoginMethod::Passkey && $context->passkeyUserVerified) {
            return true;
        }
        if ($context->secondFactorAt !== null) {
            return true;
        }

        return match ($context->method) {
            // Upstream trust never covers an account with administrative rights: it
            // needs a factor of its own, whatever the sign-in method's trust says.
            LoginMethod::Oidc, LoginMethod::Plex, LoginMethod::Header => ! $this->holdsAdministrativePermission($user) && $this->trusts($context),
            LoginMethod::Password, LoginMethod::Passkey => false,
        };
    }

    /**
     * Whether redeeming a recovery invitation through this way proves the account's own factor by itself
     * (ADR-0029): a new passkey does, a password does not, and an upstream sign-in does when the door would
     * let it through (trust of the method, never for administrative permissions).
     */
    public function redemptionProves(User $user, LoginMethod $method, string $providerKey, MfaEvidence $evidence): bool
    {
        return match ($method) {
            LoginMethod::Passkey => true,
            LoginMethod::Password => false,
            LoginMethod::Oidc, LoginMethod::Plex, LoginMethod::Header => $this->isSatisfied($user, SessionAuthContext::upstream($user, $method, $evidence, $providerKey)),
        };
    }

    /** Whether the account has a second factor of its own: a confirmed authenticator app or a passkey. */
    public function hasSecondFactor(User $user): bool
    {
        return $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null
            || $user->passkeys()->exists();
    }

    private function trusts(SessionAuthContext $context): bool
    {
        return match ($this->methods->mfaTrust($context->method, $context->providerKey)) {
            UpstreamMfaTrust::TrustUpstream => true,
            // Only an ID token says what the upstream sign-in proved (amr, Spec 9.3).
            UpstreamMfaTrust::TrustIfProven => $context->method === LoginMethod::Oidc && $context->upstreamEvidence === MfaEvidence::Proven,
            UpstreamMfaTrust::RequireOwnFactor => false,
        };
    }
}
