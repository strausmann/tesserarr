<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Mfa;

use App\Identity\Identity;
use App\Identity\LoginMethod;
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
 * The Plex sign-in leaves a marker of another kind (`plex`): Plex sends no
 * `auth_time`, so none is invented. What counts is the moment this server saw
 * the approval of a PIN started in this very session (by its own clock), at
 * most PLEX_START_WINDOW after the start, and then at most
 * ConfirmationProof::TTL_SECONDS. It is bound to the identity it signed in
 * through (never one that waits for the account's own factor). "Fresh" means
 * "an approval was just completed in this browser", not "signed in at Plex
 * again": the approval page uses a session plex.tv may already hold. The kind
 * and the identity are part of the HMAC, so a Plex marker is never an OIDC
 * one and the other way round.
 *
 * The header sign-in (task 15) leaves a third kind (`header`): the same
 * rules as for Plex, measured from the sign-in by this server's clock,
 * bound to the identity it signed in through. The difference is the risk,
 * which the operator accepted: a header entry needs no approval, so any open
 * portal session in a browser can mint the offer. That is why the dialog's
 * POST is the only way to use it, and why the holder is told by mail.
 *
 * consume() hands it out once: a ConfirmationProof is issued from it, and
 * that proof is single use with the usual lifetime.
 */
final class UpstreamBootstrap
{
    private const SESSION_KEY = 'mfa.upstream_bootstrap';

    private const LEEWAY_SECONDS = 60;

    /** The longest a Plex PIN may wait between its start and its approval for the approval to count. */
    public const PLEX_START_WINDOW = 600;

    public const KIND_OIDC = 'oidc';

    public const KIND_PLEX = 'plex';

    public const KIND_HEADER = 'header';

    public function __construct(private readonly Cache $cache) {}

    public function remember(Session $session, User $user, string $providerKey, ?int $authTime, int $maxAge): void
    {
        $this->store($session, [
            'user' => (int) $user->getKey(),
            'kind' => self::KIND_OIDC,
            'provider' => $providerKey,
            'identity' => 0,
            'auth_time' => $authTime,
            'max_age' => $maxAge,
            'started' => 0,
            'at' => CarbonImmutable::now()->getTimestamp(),
        ]);
    }

    /**
     * The marker of a Plex sign-in: $observed is when this server saw the
     * approval, $started when the PIN was started. Nothing is written when
     * the approval came too long after the start (the PIN waited, it is not
     * "just approved").
     */
    public function rememberPlex(Session $session, User $user, Identity $identity, CarbonImmutable $started, CarbonImmutable $observed): void
    {
        if ($observed->getTimestamp() - $started->getTimestamp() > self::PLEX_START_WINDOW || $observed < $started
            || $identity->requires_own_factor || (int) $identity->user_id !== (int) $user->getKey() || $identity->method !== LoginMethod::Plex->value) {
            return;
        }
        $this->store($session, [
            'user' => (int) $user->getKey(),
            'kind' => self::KIND_PLEX,
            'provider' => 'plex',
            'identity' => (int) $identity->getKey(),
            'auth_time' => 0,
            'max_age' => 0,
            'started' => $started->getTimestamp(),
            'at' => $observed->getTimestamp(),
        ]);
    }

    /**
     * The marker of a header sign-in (task 15, operator ruling 09.12.2026),
     * written after the session was regenerated. A header entry needs no
     * interaction at all, so the marker alone proves little: it is only an
     * offer. Nothing is used until the person presses the button of the
     * confirmation dialog (consumeKind(), by POST), within
     * ConfirmationProof::TTL_SECONDS. Never through an identity that waits for
     * the own factor.
     */
    public function rememberHeader(Session $session, User $user, Identity $identity): void
    {
        if ($identity->requires_own_factor || (int) $identity->user_id !== (int) $user->getKey() || $identity->method !== LoginMethod::Header->value) {
            return;
        }
        $this->store($session, [
            'user' => (int) $user->getKey(),
            'kind' => self::KIND_HEADER,
            'provider' => 'header',
            'identity' => (int) $identity->getKey(),
            'auth_time' => 0,
            'max_age' => 0,
            'started' => 0,
            'at' => CarbonImmutable::now()->getTimestamp(),
        ]);
    }

    /** @param  array<string, int|string|null>  $entry */
    private function store(Session $session, array $entry): void
    {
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
        return $this->consumeKind($session, $user) !== null;
    }

    /** Uses the marker up and says which kind it was (KIND_OIDC, KIND_PLEX, KIND_HEADER); null when there was none to use. */
    public function consumeKind(Session $session, User $user): ?string
    {
        $entry = $this->valid($session, $user, $session->pull(self::SESSION_KEY));
        if ($entry === null) {
            return null;
        }

        // Two parallel requests of one session can both read the marker before
        // either saves the session: an atomic add in the shared cache lets one through.
        return $this->cache->add('mfa.upstream_bootstrap.used.'.$entry['hash'], true, ConfirmationProof::TTL_SECONDS + 60) ? $entry['kind'] : null;
    }

    public function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /** @return array{user: int, kind: string, provider: string, identity: int, auth_time: int, max_age: int, started: int, at: int, hash: string}|null */
    private function valid(Session $session, User $user, mixed $entry): ?array
    {
        if (! is_array($entry) || ! is_int($entry['user'] ?? null) || ! is_string($entry['kind'] ?? null) || ! is_string($entry['provider'] ?? null)
            || ! is_int($entry['identity'] ?? null) || ! is_int($entry['auth_time'] ?? null) || ! is_int($entry['max_age'] ?? null)
            || ! is_int($entry['started'] ?? null) || ! is_int($entry['at'] ?? null) || ! is_string($entry['hash'] ?? null)) {
            return null;
        }
        $fields = ['user' => $entry['user'], 'kind' => $entry['kind'], 'provider' => $entry['provider'], 'identity' => $entry['identity'], 'auth_time' => $entry['auth_time'], 'max_age' => $entry['max_age'], 'started' => $entry['started'], 'at' => $entry['at']];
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
        if ($now - $entry['at'] > ConfirmationProof::TTL_SECONDS || $entry['at'] > $now) {
            return null;
        }
        $fresh = match ($entry['kind']) {
            self::KIND_OIDC => $context->method === LoginMethod::Oidc
                && $now - $entry['auth_time'] <= $entry['max_age'] + self::LEEWAY_SECONDS && $entry['auth_time'] - $now <= self::LEEWAY_SECONDS,
            // The method check is isolated by its own test (a Plex marker in a session of another method with provider key `plex`).
            self::KIND_PLEX => $context->method === LoginMethod::Plex && $this->plexIdentityUsable($user, $entry),
            self::KIND_HEADER => $context->method === LoginMethod::Header && $this->identityUsable($user, $entry['identity'], LoginMethod::Header),
            default => false,
        };

        return $fresh ? [...$fields, 'hash' => $entry['hash']] : null;
    }

    /** @param  array{identity: int, started: int, at: int}  $entry */
    private function plexIdentityUsable(User $user, array $entry): bool
    {
        if ($entry['at'] < $entry['started'] || $entry['at'] - $entry['started'] > self::PLEX_START_WINDOW || $user->locked_at !== null) {
            return false;
        }
        $identity = Identity::query()->find($entry['identity']);

        return $identity !== null && (int) $identity->user_id === (int) $user->getKey()
            && $identity->method === LoginMethod::Plex->value && ! $identity->requires_own_factor;
    }

    private function identityUsable(User $user, int $identityId, LoginMethod $method): bool
    {
        if ($user->locked_at !== null) {
            return false;
        }
        $identity = Identity::query()->find($identityId);

        return $identity !== null && (int) $identity->user_id === (int) $user->getKey()
            && $identity->method === $method->value && ! $identity->requires_own_factor;
    }

    /** @param  array<string, int|string|null>  $fields */
    private static function hash(array $fields, string $sessionId): string
    {
        return hash_hmac('sha256', implode('|', [...array_map(fn ($v) => (string) $v, $fields), $sessionId]), (string) config('app.key'));
    }
}
