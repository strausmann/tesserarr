<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Identity\Oidc\OidcProvider;
use App\Identity\Oidc\OidcProviderRegistry;
use App\Mfa\ConfirmationProof;
use App\Mfa\SecurityAction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * Makes and finds link intents (task 16, Spec 9.2): the one-time mark that
 * lets the signed-in account bind one more sign-in method (an OIDC
 * provider, Plex, the header of a forward-auth proxy).
 *
 * begin() needs a ConfirmationProof of the action `link_identity`: a fresh
 * passkey assertion or TOTP code of this account, used up by the request that
 * asks for the intent. It is not `password.confirm` and opens nothing else.
 * The intent is bound to the account, the session, the target method and the
 * provider; it lives five minutes and is used once, by
 * IdentityLinker::link(). The mark itself stays in the session (`link_pending`);
 * the database holds its hash.
 *
 * An intent never signs anybody in: the callbacks that find one bind the
 * identity to the account the intent belongs to, and nothing else.
 */
final class LinkIntentService
{
    public const TTL_SECONDS = 300;

    /** The session key of the pending mark: array{token: string, method: string, provider: int|null}. */
    public const SESSION_KEY = 'link_pending';

    public function __construct(
        private readonly LoginMethodSettings $methods,
        private readonly OidcProviderRegistry $providers,
    ) {}

    /**
     * @throws LinkRefused NO_INTENT without a usable proof, UNAVAILABLE for a target that is switched off or no
     *                     link target, PROVIDER_TAKEN when the account has an identity at that provider already
     */
    public function begin(User $user, ConfirmationProof $proof, LoginMethod $target, ?int $oidcProviderId = null, ?Session $session = null): LinkIntent
    {
        self::assertProof($user, $proof);
        $this->assertTarget($target, $oidcProviderId);
        if ($target !== LoginMethod::Header && $this->linkedAt($user, $target, $oidcProviderId)) {
            throw new LinkRefused(LinkRefused::PROVIDER_TAKEN);
        }

        $session ??= app('request')->session();
        $token = Str::random(64);
        $intent = LinkIntent::query()->forceCreate([
            'user_id' => $user->getKey(),
            'session_id_hash' => self::sessionHash($session),
            'target_method' => $target->value,
            'target_provider_id' => $oidcProviderId,
            'token_hash' => self::hashOf($token),
            'expires_at' => CarbonImmutable::now()->addSeconds(self::TTL_SECONDS),
        ]);
        $intent->plainToken = $token;
        $session->put(self::SESSION_KEY, ['token' => $token, 'method' => $target->value, 'provider' => $oidcProviderId]);

        return $intent;
    }

    /**
     * The usable intent of this session for $user, or null: no mark in the
     * session, an unknown one, another account or session, a used one or
     * one older than five minutes. $method narrows it to one target.
     */
    public function pending(Session $session, User $user, ?LoginMethod $method = null): ?LinkIntent
    {
        $entry = $session->get(self::SESSION_KEY);
        if (! is_array($entry) || ! is_string($entry['token'] ?? null)) {
            return null;
        }
        if ($method !== null && ($entry['method'] ?? null) !== $method->value) {
            return null;
        }

        return LinkIntent::query()
            ->where('token_hash', self::hashOf($entry['token']))
            ->where('user_id', $user->getKey())
            ->where('session_id_hash', self::sessionHash($session))
            ->whereNull('used_at')
            ->where('expires_at', '>', CarbonImmutable::now())
            ->first();
    }

    /** Forgets the mark of this session (whatever came of it). */
    public function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /**
     * The proof must be of this account, for linking, still valid and of a
     * second factor of the account itself (a passkey assertion or a TOTP
     * code): the password and the first-factor offers are refused.
     *
     * @throws LinkRefused
     */
    public static function assertProof(User $user, ConfirmationProof $proof): void
    {
        if (! $proof->kind->isSecondFactor() || ! $proof->isValidFor((int) $user->getKey(), SecurityAction::LinkIdentity, CarbonImmutable::now())) {
            throw new LinkRefused(LinkRefused::NO_INTENT);
        }
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function sessionHash(Session $session): string
    {
        return hash('sha256', $session->getId());
    }

    /** @throws LinkRefused */
    private function assertTarget(LoginMethod $target, ?int $oidcProviderId): void
    {
        $valid = match ($target) {
            LoginMethod::Oidc => $oidcProviderId !== null && $this->providers->isEnabled($oidcProviderId),
            LoginMethod::Plex, LoginMethod::Header => $oidcProviderId === null,
            LoginMethod::Password, LoginMethod::Passkey => false,
        };
        if (! $valid || ($target !== LoginMethod::Oidc && ! $this->methods->enabled($target))) {
            throw new LinkRefused(LinkRefused::UNAVAILABLE);
        }
    }

    /** Has the account an identity at this provider (one per provider and account)? */
    private function linkedAt(User $user, LoginMethod $target, ?int $oidcProviderId): bool
    {
        $key = $target === LoginMethod::Oidc ? OidcProvider::KEY_PREFIX.$oidcProviderId : $target->value;

        return Identity::query()->where('user_id', $user->getKey())->where('method', $target->value)->where('provider_key', $key)->exists();
    }
}
