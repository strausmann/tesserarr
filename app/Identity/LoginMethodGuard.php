<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Concurrency\ConcurrencyBarrier;
use App\Concurrency\InvariantGuard;
use App\Identity\Header\HeaderAuthConfig;
use App\Identity\Header\HeaderAuthMisconfigured;
use App\Identity\Oidc\OidcProvider;
use App\Identity\Oidc\OidcProviderRegistry;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;

/**
 * An account always keeps one way to sign in (task 16, Spec 9.2): the
 * identities, the passkeys and a set password together are never fewer than
 * one after a change. Everything that removes one of them runs through
 * assertKeepsOne(): unlinking an identity, deleting a passkey, removing the
 * password.
 *
 * The check is serialised per account: the change is made, then the
 * transaction-level advisory lock `tesserarr.login-methods.<user id>` is
 * taken, then the methods are counted (InvariantGuard). Two removals at
 * once (a passkey and an identity, each leaving "the other one") cannot both
 * count the other still there: the second waits at the lock, counts after
 * the first committed and is refused. Race barrier `login-methods.check`
 * after the change, before the count.
 */
final class LoginMethodGuard
{
    public const LOCK_PREFIX = 'tesserarr.login-methods.';

    public function __construct(
        private readonly InvariantGuard $invariants,
        private readonly ConcurrencyBarrier $barrier,
        private readonly ConnectionInterface $db,
        private readonly LoginMethodSettings $settings,
        private readonly OidcProviderRegistry $providers,
    ) {}

    /**
     * Runs $change in a transaction and keeps at least one sign-in method of
     * $user; the change is rolled back when none would be left.
     *
     * @param  callable(): mixed  $change
     *
     * @throws LastLoginMethodProtected
     */
    public function assertKeepsOne(User $user, callable $change): void
    {
        $this->invariants->underLock(
            self::lockKey((int) $user->getKey()),
            function () use ($change): void {
                $change();
                $this->barrier->reached('login-methods.check');
            },
            fn (): bool => $this->methods($user) >= 1,
            new LastLoginMethodProtected,
        );
    }

    /**
     * Runs an operator's $change, which turns off or removes the identities of $method (at $providerKey, or at any
     * provider of the method when null), and refuses it when an account would be left without a usable way to sign in
     * (#222, ADR-0022). Rolled back and SignInMethodsInUse thrown, naming how many accounts.
     *
     * Which accounts count: those that hold such an identity, are not locked and have a usable way in now. The count is
     * methods(), the one definition the account's own removals use. An account that has none now loses nothing by
     * the change, and a locked account cannot sign in anyway (its unlocking is the operator's act, ADR-0022).
     *
     * Lock order, as in assertKeepsOne(): the change first (row locks), then the advisory lock of each account in id
     * order, then the count. The accounts of two operators are locked in the same order and a self-service removal
     * holds one lock after its row lock, so none of them waits in a circle. The race barrier is the same
     * `login-methods.check` as in assertKeepsOne(): after the change, before the locks.
     *
     * @param  callable(): mixed  $change
     *
     * @throws SignInMethodsInUse
     */
    public function assertNoneLockedOut(string $method, ?string $providerKey, callable $change): void
    {
        $this->db->transaction(function () use ($method, $providerKey, $change): void {
            $candidates = $this->db->table('identities')->join('users', 'users.id', '=', 'identities.user_id')
                ->where('identities.method', $method)->whereNull('users.locked_at')
                ->when($providerKey !== null, fn ($query) => $query->where('identities.provider_key', $providerKey))
                ->distinct()->orderBy('identities.user_id')->pluck('identities.user_id')->map(fn ($id) => (int) $id)->all();
            $usable = array_values(array_filter($candidates, fn (int $id) => $this->methodsOf($id) >= 1));

            $change();
            $this->barrier->reached('login-methods.check');

            foreach ($usable as $id) {
                $this->db->select('select pg_advisory_xact_lock(hashtext(?))', [self::lockKey($id)]);
            }
            $lost = count(array_filter($usable, fn (int $id) => $this->methodsOf($id) === 0));
            if ($lost > 0) {
                throw new SignInMethodsInUse($lost);
            }
        });
    }

    /** The key of the advisory lock of one account (hashtext of it is the lock). */
    public static function lockKey(int $userId): string
    {
        return self::LOCK_PREFIX.$userId;
    }

    /**
     * The sign-in methods of $user that can be used right now, counted now:
     * a set password, passkeys and identities, each only while the operator
     * has that method switched on (an identity of a provider also while the
     * provider is enabled). A method that cannot sign in is no way in.
     */
    public function methods(User $user): int
    {
        return $this->methodsOf((int) $user->getKey());
    }

    private function methodsOf(int $id): int
    {
        $count = 0;
        if ($this->settings->enabled(LoginMethod::Password) && $this->db->table('users')->where('id', $id)->whereNotNull('password')->exists()) {
            $count++;
        }
        if ($this->settings->enabled(LoginMethod::Passkey)) {
            $count += (int) $this->db->table('passkeys')->where('user_id', $id)->count();
        }
        foreach ($this->db->table('identities')->where('user_id', $id)->get(['method', 'provider_key']) as $identity) {
            if ($this->identityUsable((string) $identity->method, (string) $identity->provider_key)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Can an identity sign in right now? OIDC is switched on per provider
     * (the provider must be enabled), Plex and the header by their setting; a header identity
     * also only in the namespace of the configured subject header.
     */
    public function identityUsable(string $method, string $providerKey): bool
    {
        $login = LoginMethod::tryFrom($method);
        if ($login === null) {
            return false;
        }
        if ($login === LoginMethod::Oidc) {
            $id = OidcProvider::idOf($providerKey);

            return $id !== null && $this->providers->isEnabled($id);
        }

        if (! $this->settings->enabled($login)) {
            return false;
        }
        if ($login === LoginMethod::Header) {
            // The header namespace follows the configured subject header: an identity of an old one is never found again.
            try {
                $config = HeaderAuthConfig::fromConfig((array) config('tesserarr.header_auth'));

                // Only while a request can pass at all (HeaderAuthConfig::setupProblem, as the middleware asks),
                // and in the namespace of today's subject header.
                return $config->setupProblem() === null && $providerKey === $config->providerKey();
            } catch (HeaderAuthMisconfigured) {
                return false;
            }
        }

        return true;
    }
}
