<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Concurrency\ConcurrencyBarrier;
use App\Concurrency\InvariantGuard;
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
        $id = (int) $user->getKey();
        $count = 0;
        if ($this->settings->enabled(LoginMethod::Password) && $this->db->table('users')->where('id', $id)->whereNotNull('password')->exists()) {
            $count++;
        }
        if ($this->settings->enabled(LoginMethod::Passkey)) {
            $count += (int) $this->db->table('passkeys')->where('user_id', $id)->count();
        }
        $enabledProviders = null;
        foreach ($this->db->table('identities')->where('user_id', $id)->get(['method', 'provider_key']) as $identity) {
            $method = LoginMethod::tryFrom((string) $identity->method);
            // OIDC is switched on per provider, Plex and the header by their setting.
            if ($method === null || ($method !== LoginMethod::Oidc && ! $this->settings->enabled($method))) {
                continue;
            }
            if ($method === LoginMethod::Oidc) {
                $enabledProviders ??= $this->providers->enabledIds();
                if (! in_array(OidcProvider::idOf((string) $identity->provider_key), $enabledProviders, true)) {
                    continue;
                }
            }
            $count++;
        }

        return $count;
    }
}
