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
use App\Mfa\LiveSession;
use App\Mfa\MfaPolicy;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;

/**
 * An account always keeps one way to sign in (task 16, Spec 9.2): the
 * identities, the passkeys and a set password together are never fewer than
 * one after a change. Everything that removes one of them runs through
 * assertKeepsOne(): unlinking an identity, deleting a passkey, removing the
 * password. What an operator does to a method as a whole runs through
 * assertNoneLockedOut() (#222, ADR-0025).
 *
 * Two kinds of lock, always taken in this order: the transaction lock of the
 * whole guard (`GLOBAL_LOCK`, shared by the accounts' own changes and by what
 * creates an identity of Plex or the header sign-in, exclusive for an
 * operator's change) and, for a self-service removal, the advisory lock
 * `tesserarr.login-methods.<user id>`. The change is made first, then the
 * locks are taken, then the methods are counted (InvariantGuard). Two removals
 * at once (a passkey and an identity, each leaving "the other one") cannot
 * both count the other still there: the second waits at the lock of the
 * account, counts after the first committed and is refused. Race barrier
 * `login-methods.check` after the change, before the locks.
 */
final class LoginMethodGuard
{
    public const LOCK_PREFIX = 'tesserarr.login-methods.';

    /** The lock of the guard as a whole; its key is no account lock (those end in a number after the dot). */
    public const GLOBAL_LOCK = 'tesserarr.login-methods-all';

    /** Accounts counted in one query. */
    private const CHUNK = 1000;

    public function __construct(
        private readonly InvariantGuard $invariants,
        private readonly ConcurrencyBarrier $barrier,
        private readonly ConnectionInterface $db,
        private readonly LoginMethodSettings $settings,
        private readonly OidcProviderRegistry $providers,
        private readonly MfaPolicy $mfa,
    ) {}

    /**
     * Runs $change in a transaction and keeps at least one sign-in method of
     * $user; the change is rolled back when none would be left. Once the dead
     * entries of an account are all that is left, removing one of them is
     * allowed: the count of usable ways does not fall (ADR-0025).
     *
     * @param  callable(): mixed  $change
     *
     * @throws LastLoginMethodProtected
     */
    public function assertKeepsOne(User $user, callable $change): void
    {
        $id = (int) $user->getKey();
        // What the account had before: a removal that does not lower the count of usable ways (a dead entry, or an
        // account with none already) takes nothing from it and is allowed (M1, ADR-0025).
        $before = $this->methods($user);
        $this->invariants->underLock(
            self::lockKey($id),
            function () use ($change): void {
                // First the actor (ADR-0030); the artisan processes of the race tests have none.
                LiveSession::lockActor();
                $change();
                $this->barrier->reached('login-methods.check');
                // After the change, before the account lock: an operator's change and this one never wait in a circle.
                $this->lockAll(exclusive: false);
            },
            fn (): bool => ($left = $this->methods($user)) >= 1 || $left >= $before,
            new LastLoginMethodProtected,
        );
    }

    /**
     * Runs an operator's $change, which turns off or removes the identities of $method (at $providerKey, or at any
     * provider of the method when null), and refuses it when an account would be left without a usable way to sign in
     * (#222, ADR-0025). Rolled back and SignInMethodsInUse thrown, naming how many accounts.
     *
     * Which accounts count: those that hold such a usable identity, are not locked, and have no usable way in after the
     * change. An account that would have none with the method still on loses nothing, and a locked account cannot sign
     * in anyway (its unlocking is the operator's act, ADR-0025). The count is set-based (withoutAWay()) and equals
     * methods() == 0 for each account.
     *
     * Order: the change (row locks), then the exclusive lock of the guard, then the accounts are read and counted.
     * Nothing is counted before the lock: an account that gets a way meanwhile would be missed.
     * A self-service removal, the creation of a Plex or header identity and a link hold the lock shared, so each of them
     * is either counted here or waits and sees the result. For a provider of OIDC the accounts are read before the
     * change (the caller holds the row of the provider: nothing binds to it meanwhile). The change switches the method
     * off and removes no identity: the count needs them.
     *
     * @param  callable(): mixed  $change
     *
     * @throws SignInMethodsInUse
     */
    public function assertNoneLockedOut(string $method, ?string $providerKey, callable $change): void
    {
        $this->db->transaction(function () use ($method, $providerKey, $change): void {
            $keys = $this->usableKeys($method, $providerKey);
            $before = $this->holders($method, $keys);
            LiveSession::lockActor();

            $change();
            $this->barrier->reached('login-methods.check');
            $this->lockAll(exclusive: true);

            // Both under the lock, and in this order: an account that gets a way between the two reads is counted.
            $without = $this->withoutAWay($providerKey !== null ? $before : $this->holders($method, $keys));
            $anyway = $this->withoutAWay($without, LoginMethod::from($method), $keys);
            $lost = count(array_diff($without, $anyway));
            if ($lost > 0) {
                throw new SignInMethodsInUse($lost);
            }
        });
    }

    /**
     * The transaction lock of the guard as a whole, see the class comment. Nothing that holds the lock of an account
     * waits for it, and it is taken after the change of its holder, so it closes no circle.
     */
    public function lockAll(bool $exclusive = false): void
    {
        $this->db->select($exclusive ? 'select pg_advisory_xact_lock(hashtext(?))' : 'select pg_advisory_xact_lock_shared(hashtext(?))', [self::GLOBAL_LOCK]);
    }

    /**
     * For what creates an identity of $method (a redemption, a link): the shared lock, then the answer whether the
     * method is on. False when an operator switched it off meanwhile; then nothing may be created through it.
     * OIDC is serialised by the row of its provider and needs none of this. Call it after the account rows are locked:
     * an operator's change holds the operator's own row before it waits for the guard (ADR-0035).
     */
    public function enterMethod(LoginMethod $method): bool
    {
        $this->lockAll(exclusive: false);

        return $this->settings->enabled($method);
    }

    /**
     * The provider keys of $method that can sign in right now (see identityUsable()), read before the change.
     *
     * @return list<string>
     */
    private function usableKeys(string $method, ?string $providerKey): array
    {
        $login = LoginMethod::from($method);
        // Password and passkey have no provider: they are usable while switched on.
        if ($login === LoginMethod::Password || $login === LoginMethod::Passkey) {
            return $this->settings->enabled($login) ? ['local'] : [];
        }
        $key = match (true) {
            $providerKey !== null => $providerKey,
            $login === LoginMethod::Plex => 'plex',
            $login === LoginMethod::Header => $this->headerKey(),
            default => null,
        };

        return $key !== null && $this->identityUsable($method, $key) ? [$key] : [];
    }

    private function headerKey(): ?string
    {
        try {
            return HeaderAuthConfig::fromConfig((array) config('tesserarr.header_auth'))->providerKey();
        } catch (HeaderAuthMisconfigured) {
            return null;
        }
    }

    /**
     * The accounts that hold an identity of $method at one of $keys and are not locked.
     *
     * @param  list<string>  $keys
     * @return list<int>
     */
    private function holders(string $method, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        // Password and passkeys belong to the account itself; an identity to a provider key. A switched-off way is
        // none, so its account has nothing to lose here.
        $query = match (LoginMethod::from($method)) {
            LoginMethod::Password => $this->db->table('users')->whereNotNull('password')->whereNull('password_disabled_at')->whereNull('locked_at')->select('users.id as user_id'),
            LoginMethod::Passkey => $this->db->table('passkeys')->join('users', 'users.id', '=', 'passkeys.user_id')
                ->whereNull('passkeys.disabled_at')->whereNull('users.locked_at')->select('passkeys.user_id'),
            default => $this->db->table('identities')->join('users', 'users.id', '=', 'identities.user_id')
                ->where('identities.method', $method)->whereIn('identities.provider_key', $keys)
                ->whereNull('identities.disabled_at')->whereNull('users.locked_at')->select('identities.user_id'),
        };

        return array_values(array_unique($query->pluck('user_id')->map(fn ($id) => (int) $id)->all()));
    }

    /**
     * Which of the accounts $ids have no usable way to sign in now: the set-based form of methods() == 0, in a
     * query per thousand accounts. The two must agree (a test holds them against each other).
     *
     * With $stillOn, the method counts as on at $keys although it is switched off by now: who has no way then
     * either loses nothing with it.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $keys
     * @return list<int>
     */
    private function withoutAWay(array $ids, ?LoginMethod $stillOn = null, array $keys = []): array
    {
        $oidc = array_map(fn (int $id) => OidcProvider::KEY_PREFIX.$id, $this->providers->enabledIds());
        if ($stillOn === LoginMethod::Oidc) {
            $oidc = array_values(array_unique([...$oidc, ...$keys]));
        }
        $plex = $stillOn === LoginMethod::Plex || $this->settings->enabled(LoginMethod::Plex);
        $header = $this->settings->enabled(LoginMethod::Header) ? $this->headerKey() : null;
        $header = $header !== null && $this->identityUsable('header', $header) ? $header : null;
        if ($stillOn === LoginMethod::Header) {
            $header = $keys[0] ?? $header;
        }
        $password = $stillOn === LoginMethod::Password || $this->settings->enabled(LoginMethod::Password);
        $passkey = $stillOn === LoginMethod::Passkey || $this->settings->enabled(LoginMethod::Passkey);

        // As methodsOf(): the new way of a recovery that still waits for the second factor counts only where the account
        // has no other way that is not switched off, whether or not that other one is on today.
        // An identity that waits for an own factor the account does not have signs nobody in (OidcSignIn refuses it).
        $factor = '(users.two_factor_secret is not null and users.two_factor_confirmed_at is not null'
            .' or exists (select 1 from passkeys f where f.user_id = users.id))';
        $noted = "users.recovery_pending->>'way'";
        $notedId = "(users.recovery_pending->>'id')::bigint";
        $unproven = '(users.recovery_pending is not null and (exists (select 1 from passkeys k where k.user_id = users.id and k.disabled_at is null)'
            ." or exists (select 1 from identities o where o.user_id = users.id and o.disabled_at is null and o.method not in ('password', 'passkey')"
            ." and (o.requires_own_factor = false or {$factor})"
            ." and not ({$noted} = 'identity' and o.id = {$notedId}))"
            ." or ({$noted} <> 'password' and users.password is not null and users.password_disabled_at is null)))";
        $lost = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $found = $this->db->table('users')->whereIn('id', $chunk)
                ->when($password, fn ($query) => $query->where(fn ($none) => $none->whereNull('password')->orWhereNotNull('password_disabled_at')
                    ->orWhereRaw("({$unproven} and {$noted} = 'password')")))
                ->when($passkey, fn ($query) => $query->whereNotExists(fn ($sub) => $sub->selectRaw('1')->from('passkeys')->whereColumn('passkeys.user_id', 'users.id')->whereNull('passkeys.disabled_at')))
                ->whereNotExists(function ($sub) use ($oidc, $plex, $header, $unproven, $noted, $notedId, $factor): void {
                    $sub->selectRaw('1')->from('identities')->whereColumn('identities.user_id', 'users.id')->whereNull('identities.disabled_at')
                        ->whereRaw("(identities.requires_own_factor = false or {$factor})")
                        ->whereRaw("not ({$unproven} and {$noted} = 'identity' and identities.id = {$notedId})")->where(function ($any) use ($oidc, $plex, $header): void {
                            $any->whereRaw('false');
                            if ($oidc !== []) {
                                $any->orWhere(fn ($q) => $q->where('identities.method', LoginMethod::Oidc->value)->whereIn('identities.provider_key', $oidc));
                            }
                            if ($plex) {
                                $any->orWhere(fn ($q) => $q->where('identities.method', LoginMethod::Plex->value));
                            }
                            if ($header !== null) {
                                $any->orWhere(fn ($q) => $q->where('identities.method', LoginMethod::Header->value)->where('identities.provider_key', $header));
                            }
                        });
                })
                ->pluck('id');
            foreach ($found as $id) {
                $lost[] = (int) $id;
            }
        }

        return $lost;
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
        // Ways a recovery switched off are none (ADR-0037). Its new way, while it waits for the second factor, is not
        // yet shown to be the holder's: it counts only where the account has no other way that is not switched off,
        // whether or not that other one is on today. So the holder's ways stay protected, and a method can be switched
        // off under a waiting note, which then has no effect.
        $user = User::query()->find($id);
        $usable = $user?->hasPassword() === true;
        $passkeys = (int) $this->db->table('passkeys')->where('user_id', $id)->whereNull('disabled_at')->count();
        $identities = $this->db->table('identities')->where('user_id', $id)->whereNull('disabled_at')
            ->whereNotIn('method', [LoginMethod::Password->value, LoginMethod::Passkey->value])->get(['id', 'method', 'provider_key', 'requires_own_factor']);
        // An identity that waits for an own factor the account does not have signs nobody in (OidcSignIn::result).
        if ($user !== null && ! $this->mfa->hasSecondFactor($user)) {
            $identities = $identities->reject(fn (object $identity): bool => (bool) $identity->requires_own_factor);
        }
        $noted = $user?->recovery_pending;
        if ($noted !== null) {
            $others = $identities->reject(fn (object $identity): bool => $noted['way'] === DisabledSignIns::IDENTITY && (int) $identity->id === $noted['id']);
            if ($passkeys > 0 || $others->isNotEmpty() || ($usable && $noted['way'] !== DisabledSignIns::PASSWORD)) {
                $identities = $others;
                $usable = $usable && $noted['way'] !== DisabledSignIns::PASSWORD;
            }
        }
        $count = $usable && $this->settings->enabled(LoginMethod::Password) ? 1 : 0;
        if ($this->settings->enabled(LoginMethod::Passkey)) {
            $count += $passkeys;
        }
        foreach ($identities as $identity) {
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
        // The rows of `password` and `passkey` (provider `local`, made when an invitation is redeemed with one of them)
        // only record how the account began; the password and the passkeys themselves are counted, once (I1).
        if ($login === null || $login === LoginMethod::Password || $login === LoginMethod::Passkey) {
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
