<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Identity\LoginMethod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * How the account of this session signed in (task 12, Spec 9.3): the method,
 * when a second factor was proven in this session (a TOTP code, a recovery
 * code, a passkey of the challenge or a factor just set up), whether the
 * sign-in was a passkey with user verification, and what an upstream sign-in
 * reported about its own second factor (with the OIDC provider, K24).
 * MfaPolicy::isSatisfied() decides with it.
 *
 * Kept in the session, bound to the account: a context of another account
 * (or none, as after a "remember me" sign-in) counts as no second factor.
 * Every sign-in writes a new one (App\Mfa\RecordsSignInContext).
 */
final readonly class SessionAuthContext
{
    public const SESSION_KEY = 'mfa.context';

    public function __construct(
        public int $userId,
        public LoginMethod $method,
        public ?CarbonImmutable $secondFactorAt = null,
        public bool $passkeyUserVerified = false,
        public MfaEvidence $upstreamEvidence = MfaEvidence::NotProven,
        public ?string $providerKey = null,
        // Task 13: an identity bound by auto-link whose account has not yet
        // proven its own second factor. While set, only that factor counts.
        public ?int $pendingIdentityId = null,
        // Which passkey signed in, and whether "remember me" did: a review after a recovery asks (ADR-0037).
        public ?int $passkeyId = null,
        public bool $recalled = false,
        // Which linked identity signed in (OIDC, Plex, header): an account can hold two of one provider.
        public ?int $identityId = null,
    ) {}

    /** A sign-in through an upstream method (OIDC, Plex, header) and what it reported. */
    public static function upstream(User $user, LoginMethod $method, MfaEvidence $evidence, ?string $providerKey, ?int $pendingIdentityId = null, ?int $identityId = null): self
    {
        return new self((int) $user->getKey(), $method, null, false, $evidence, $providerKey, $pendingIdentityId, identityId: $identityId);
    }

    /** A sign-in with the password and nothing else (yet). */
    public static function password(User $user, bool $recalled = false): self
    {
        return new self((int) $user->getKey(), LoginMethod::Password, recalled: $recalled);
    }

    /** A sign-in with a passkey; laravel/passkeys requires user verification (UV=required). */
    public static function passkey(User $user, ?int $passkeyId = null): self
    {
        return new self((int) $user->getKey(), LoginMethod::Passkey, passkeyUserVerified: true, passkeyId: $passkeyId);
    }

    /** The same sign-in, with a second factor proven now. */
    public function withSecondFactor(?CarbonImmutable $at = null): self
    {
        return new self($this->userId, $this->method, $at ?? CarbonImmutable::now(), $this->passkeyUserVerified, $this->upstreamEvidence, $this->providerKey, $this->pendingIdentityId, $this->passkeyId, $this->recalled, $this->identityId);
    }

    /** The same sign-in, its pending identity settled (the own factor was proven). */
    public function withoutPendingIdentity(): self
    {
        return new self($this->userId, $this->method, $this->secondFactorAt, $this->passkeyUserVerified, $this->upstreamEvidence, $this->providerKey, null, $this->passkeyId, $this->recalled, $this->identityId);
    }

    public function store(Session $session): void
    {
        $session->put(self::SESSION_KEY, [
            'user' => $this->userId,
            'method' => $this->method->value,
            'second_factor_at' => $this->secondFactorAt?->getTimestamp(),
            'passkey_uv' => $this->passkeyUserVerified,
            'upstream' => $this->upstreamEvidence->name,
            'provider' => $this->providerKey,
            'pending_identity' => $this->pendingIdentityId,
            'passkey' => $this->passkeyId,
            'recalled' => $this->recalled,
            'identity' => $this->identityId,
        ]);
    }

    /** The context of $user in $session; null when there is none or it belongs to another account. */
    public static function of(Session $session, User $user): ?self
    {
        $entry = $session->get(self::SESSION_KEY);
        if (! is_array($entry) || ($entry['user'] ?? null) !== (int) $user->getKey() || ! is_string($entry['method'] ?? null)) {
            return null;
        }
        $method = LoginMethod::tryFrom($entry['method']);
        $evidence = null;
        foreach (MfaEvidence::cases() as $case) {
            if ($case->name === ($entry['upstream'] ?? null)) {
                $evidence = $case;
            }
        }
        if ($method === null || $evidence === null) {
            return null;
        }
        $at = $entry['second_factor_at'] ?? null;

        return new self(
            (int) $user->getKey(),
            $method,
            is_int($at) ? CarbonImmutable::createFromTimestamp($at) : null,
            ($entry['passkey_uv'] ?? false) === true,
            $evidence,
            is_string($entry['provider'] ?? null) ? $entry['provider'] : null,
            is_int($entry['pending_identity'] ?? null) ? $entry['pending_identity'] : null,
            is_int($entry['passkey'] ?? null) ? $entry['passkey'] : null,
            ($entry['recalled'] ?? false) === true,
            is_int($entry['identity'] ?? null) ? $entry['identity'] : null,
        );
    }

    /** Records that $user proved a second factor in $session now (keeps the method). */
    public static function proveSecondFactor(Session $session, User $user, LoginMethod $fallback = LoginMethod::Password): void
    {
        (self::of($session, $user) ?? new self((int) $user->getKey(), $fallback))->withSecondFactor()->store($session);
    }
}
