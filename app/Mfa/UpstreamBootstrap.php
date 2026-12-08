<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Session\Session;

/**
 * A fresh upstream sign-in as the one proof for setting up the first second
 * factor of an account without a password (operator ruling 02.12.2026,
 * Spec 9.3 item 3; ProofKind::UpstreamBootstrap).
 *
 * The OIDC sign-in leaves a marker in its session: the account, the provider
 * (its key, `oidc:<id>`), the `auth_time` of its ID token and max_age of the
 * provider. ConfirmationProofs offers the kind only while
 *
 * - the account has no password and no second factor, and the action sets up
 *   the first one (the same condition as the password bootstrap);
 * - the marker belongs to this account, this session (its HMAC covers the
 *   session id: a marker copied into another session does not verify) and
 *   the provider this session signed in with (SessionAuthContext);
 * - the sign-in is fresh: `auth_time` within max_age (60 s leeway) and the
 *   sign-in itself at most ConfirmationProof::TTL_SECONDS ago;
 * - the session did not sign in through an auto-linked identity that still
 *   waits for the account's own factor (task review I1).
 *
 * consume() hands it out once: a ConfirmationProof is issued from it, and
 * that proof is single use with the usual lifetime.
 */
final class UpstreamBootstrap
{
    private const SESSION_KEY = 'mfa.upstream_bootstrap';

    private const LEEWAY_SECONDS = 60;

    public function __construct(private readonly Cache $cache) {}

    public function remember(Session $session, User $user, string $providerKey, ?int $authTime, int $maxAge): void
    {
        $entry = [
            'user' => (int) $user->getKey(),
            'provider' => $providerKey,
            'auth_time' => $authTime,
            'max_age' => $maxAge,
            'at' => CarbonImmutable::now()->getTimestamp(),
        ];
        $session->put(self::SESSION_KEY, [...$entry, 'hash' => self::hash($entry, $session->getId())]);
    }

    /** Whether $user may use the marker of $session now (without using it). */
    public function usable(Session $session, User $user): bool
    {
        return $this->valid($session, $user, $session->get(self::SESSION_KEY)) !== null;
    }

    /** Uses the marker up; true once, for exactly one request. */
    public function consume(Session $session, User $user): bool
    {
        $entry = $this->valid($session, $user, $session->pull(self::SESSION_KEY));
        if ($entry === null) {
            return false;
        }

        // Two parallel requests of one session can both read the marker before
        // either saves the session: an atomic add in the shared cache lets one through.
        return $this->cache->add('mfa.upstream_bootstrap.used.'.$entry['hash'], true, ConfirmationProof::TTL_SECONDS + 60);
    }

    public function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /** @return array{user: int, provider: string, auth_time: int, max_age: int, at: int, hash: string}|null */
    private function valid(Session $session, User $user, mixed $entry): ?array
    {
        if (! is_array($entry) || ! is_int($entry['user'] ?? null) || ! is_string($entry['provider'] ?? null)
            || ! is_int($entry['auth_time'] ?? null) || ! is_int($entry['max_age'] ?? null) || ! is_int($entry['at'] ?? null)
            || ! is_string($entry['hash'] ?? null)) {
            return null;
        }
        $fields = ['user' => $entry['user'], 'provider' => $entry['provider'], 'auth_time' => $entry['auth_time'], 'max_age' => $entry['max_age'], 'at' => $entry['at']];
        if (! hash_equals(self::hash($fields, $session->getId()), $entry['hash']) || $entry['user'] !== (int) $user->getKey()) {
            return null;
        }
        $context = SessionAuthContext::of($session, $user);
        // Never for a sign-in through an auto-linked identity that waits for
        // the own factor (task review I1): there the identity proves only the
        // address at the provider, not the account.
        if ($context === null || $context->providerKey !== $entry['provider'] || $context->pendingIdentityId !== null) {
            return null;
        }
        $now = CarbonImmutable::now()->getTimestamp();
        if ($now - $entry['auth_time'] > $entry['max_age'] + self::LEEWAY_SECONDS || $entry['auth_time'] - $now > self::LEEWAY_SECONDS
            || $now - $entry['at'] > ConfirmationProof::TTL_SECONDS || $entry['at'] > $now) {
            return null;
        }

        return [...$fields, 'hash' => $entry['hash']];
    }

    /** @param  array<string, int|string|null>  $fields */
    private static function hash(array $fields, string $sessionId): string
    {
        return hash_hmac('sha256', implode('|', [...array_map(fn ($v) => (string) $v, $fields), $sessionId]), (string) config('app.key'));
    }
}
