<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Authorization\Roles;
use App\Identity\Header\HeaderAuthConfig;
use App\Identity\Header\HeaderAuthMisconfigured;
use App\Identity\LoginMethod;
use App\Identity\LoginMethodSettings;
use App\Mfa\MfaPolicy;
use App\Mfa\UpstreamMfaTrust;
use Illuminate\Database\Connection;

/**
 * The part of CarryOver that is about the ways to sign in as a whole
 * (ADR-0034). A method or provider switched off or removed since the backup,
 * or a provider whose issuer changed, is switched off, unless exactly that would leave no active operator who
 * can sign in; then it stays on with a warning. A second factor rule that the
 * backup loosens is reported, not changed.
 */
final class SignInCarryOver
{
    public function apply(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): void
    {
        $off = $this->switchOffProviders($new, $backup, $now, $result);
        $off += $this->switchOffMethods($new, $backup, $now, $result);
        if (! $this->anOperatorGetsIn($new, $backup) && ($off > 0 || $this->operators($backup) !== [])) {
            $result->wayBack = $this->wayBack($new, $backup);
        }
        $this->reportLoosened($backup, $now, $result);
        $this->openFactorWayBack($new, $result);
    }

    /** The commands of factorChanged, once the switches are what they will be. */
    private function openFactorWayBack(Connection $new, CarryOverResult $result): void
    {
        if ($result->factorChanged === [] || $this->enabled(AccessRecords::read($new), LoginMethod::Passkey)) {
            return;
        }
        foreach ($result->factorChanged as $key => $row) {
            $result->factorChanged[$key]['command'] = $row['command'].' --enable-passkey';
        }
    }

    /**
     * Whether the account could sign in with a way that is on both in the
     * backup and in the database in use, so one that survives the restore.
     * Locks are not asked.
     */
    public function getsInToday(Connection $new, AccessRecords $backup, AccessRecords $now, int $id): bool
    {
        $methods = array_values(array_filter($this->methodsOn($backup), fn (LoginMethod $method): bool => $this->enabled($now, $method)));
        $providers = array_values(array_filter(
            $this->providersOn($backup),
            fn (int $key): bool => $this->same($now, $key, $backup->providers[$key])['enabled'] ?? false,
        ));

        return $this->hasAWay($new, $backup, $id, $methods, $providers);
    }

    /** Whether the account has a way to sign in with what the backup has switched on. */
    public function getsInAsBackedUp(Connection $new, AccessRecords $backup, int $id): bool
    {
        return $this->hasAWay($new, $backup, $id, $this->methodsOn($backup), $this->providersOn($backup));
    }

    /**
     * One thing is switched off and stays off, unless exactly this takes the
     * last way an operator had: then it is put back. Where no operator got in
     * before, keeping it open would help nobody.
     *
     * @param  callable(): mixed  $switchOff
     * @param  callable(): mixed  $putBack
     * @return bool whether it is off now
     */
    private function switchOff(Connection $new, AccessRecords $backup, callable $switchOff, callable $putBack): bool
    {
        $before = $this->anOperatorGetsIn($new, $backup);
        $switchOff();
        if ($before && ! $this->anOperatorGetsIn($new, $backup)) {
            $putBack();

            return false;
        }

        return true;
    }

    /** @return int how many were switched off */
    private function switchOffProviders(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): int
    {
        $off = 0;
        foreach ($backup->providers as $id => $provider) {
            $why = $this->whyOff($now, $id, $provider);
            if (! $provider['enabled'] || $why === null) {
                continue;
            }
            $what = ['what' => sprintf('sign-in provider #%d "%s"', $id, $provider['name']), 'why' => $why];
            $set = static fn (bool $enabled) => fn () => $new->table('oidc_providers')->where('id', $id)->update(['enabled' => $enabled]);
            if ($this->switchOff($new, $backup, $set(false), $set(true))) {
                $result->switchedOff[] = $what;
                $result->providersOff[] = $id;
                $off++;
            } else {
                $result->keptOn[] = $what;
                $result->providersKept[] = $id;
            }
        }

        return $off;
    }

    /**
     * Why a provider of the backup must not stay on: it was removed, its issuer
     * is another one today, or it is switched off. Null when none of these.
     *
     * @param  array{created_at: string, issuer: string, name: string, enabled: bool, trust: string, autoLink: bool}  $provider
     * @return 'off'|'removed'|'issuer'|null
     */
    private function whyOff(AccessRecords $now, int $id, array $provider): ?string
    {
        $current = $now->providers[$id] ?? null;
        // Ids are given out again: another creation time is another provider.
        if ($current === null || $current['created_at'] !== $provider['created_at']) {
            return 'removed';
        }
        if ($current['issuer'] !== $provider['issuer']) {
            return 'issuer';
        }

        return $current['enabled'] ? null : 'off';
    }

    /** @return int how many were switched off */
    private function switchOffMethods(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): int
    {
        $off = 0;
        // What is weighed last is what stays when it is the last way: the ways
        // through somebody else first, the account's own passkey last. There is
        // no switch for OIDC as a whole, only one for each provider.
        foreach ([LoginMethod::Header, LoginMethod::Plex, LoginMethod::Password, LoginMethod::Passkey] as $method) {
            if (! $this->enabled($backup, $method) || $this->enabled($now, $method)) {
                continue;
            }
            $what = ['what' => 'sign-in method '.$method->value, 'why' => 'off'];
            $key = LoginMethodSettings::key($method);
            $stored = $new->table('app_settings')->where('key', $key)->value('value');
            $switched = $this->switchOff(
                $new,
                $backup,
                fn () => $new->table('app_settings')->updateOrInsert(['key' => $key], ['value' => 'false', 'updated_at' => now()]),
                fn () => $stored === null
                    ? $new->table('app_settings')->where('key', $key)->delete()
                    : $new->table('app_settings')->where('key', $key)->update(['value' => $stored]),
            );
            if ($switched) {
                $result->switchedOff[] = $what;
                $result->methodsOff[] = $method->value;
                $off++;
            } else {
                $result->keptOn[] = $what;
                $result->methodsKept[] = $method->value;
            }
        }

        return $off;
    }

    /**
     * The command that lets an operator in again, built from fixed words and a
     * number. The operator seen last comes first; one who is not locked before
     * one who is.
     */
    private function wayBack(Connection $new, AccessRecords $backup): string
    {
        $state = AccessRecords::read($new);
        $operators = array_values(array_filter(
            array_keys($this->operators($backup)),
            static fn (int $id): bool => isset($state->accounts[$id]),
        ));
        if ($operators === []) {
            return 'tesserarr:setup-code';
        }
        usort($operators, static fn (int $a, int $b): int => [$state->accounts[$a]['locked'], -($backup->lastSeen[$a] ?? 0), $a]
            <=> [$state->accounts[$b]['locked'], -($backup->lastSeen[$b] ?? 0), $b]);
        $id = $operators[0];
        if ($state->accounts[$id]['locked']) {
            return sprintf('tesserarr:user:unlock --id=%d', $id);
        }
        // A second factor that may be lost is replaced only through a new passkey (ADR-0029). Otherwise a link
        // sets a password or a passkey, and with both off it needs the password switched on.
        $flag = match (true) {
            $this->enabled($state, LoginMethod::Passkey) => '',
            $state->hasFactor($id) => ' --enable-passkey',
            default => $this->enabled($state, LoginMethod::Password) ? '' : ' --enable-password',
        };

        return sprintf('tesserarr:invite:recovery --id=%d%s', $id, $flag);
    }

    /** @return array<int, array{permissions: list<string>, roles: list<string>}> */
    private function operators(AccessRecords $backup): array
    {
        return array_filter($backup->rights, static fn (array $rights): bool => in_array(Roles::OPERATOR, $rights['roles'], true));
    }

    private function reportLoosened(AccessRecords $backup, AccessRecords $now, CarryOverResult $result): void
    {
        if (($now->settings[MfaPolicy::SETTING] ?? null) === true && ($backup->settings[MfaPolicy::SETTING] ?? null) !== true) {
            $result->loosened[] = 'the second factor for everybody is off again (Settings > sign-in)';
        }
        foreach ([LoginMethod::Plex, LoginMethod::Header] as $method) {
            $key = 'login.'.$method->value.'.mfa_trust';
            if ($this->enabled($backup, $method) && $this->strictness($backup->settings[$key] ?? null) < $this->strictness($now->settings[$key] ?? null)) {
                $result->loosened[] = sprintf('the second factor of %s is trusted more than before (Settings > sign-in)', $method->value);
            }
        }
        foreach ($backup->providers as $id => $provider) {
            $current = $this->same($now, $id, $provider);
            if ($current === null) {
                continue;
            }
            $name = sprintf('sign-in provider #%d "%s"', $id, $provider['name']);
            if ($this->strictness($provider['trust']) < $this->strictness($current['trust'])) {
                $result->loosened[] = $name.' has its second factor trusted more than before';
            }
            if ($provider['autoLink'] && ! $current['autoLink']) {
                $result->loosened[] = $name.' links accounts by e-mail address by itself again';
            }
        }
    }

    /**
     * The provider of $now that is the one of the backup: the same id is not
     * enough, ids are given out again.
     *
     * @param  array{created_at: string, issuer: string, name: string, enabled: bool, trust: string, autoLink: bool}  $provider
     * @return array{created_at: string, issuer: string, name: string, enabled: bool, trust: string, autoLink: bool}|null
     */
    private function same(AccessRecords $now, int $id, array $provider): ?array
    {
        $current = $now->providers[$id] ?? null;

        return $current !== null && $current['created_at'] === $provider['created_at'] && $current['issuer'] === $provider['issuer'] ? $current : null;
    }

    private function strictness(mixed $trust): int
    {
        return match (is_string($trust) ? UpstreamMfaTrust::tryFrom($trust) : null) {
            UpstreamMfaTrust::TrustUpstream => 0,
            UpstreamMfaTrust::TrustIfProven => 1,
            default => 2,
        };
    }

    /** As LoginMethodSettings decides it, over what was read from one database. */
    private function enabled(AccessRecords $records, LoginMethod $method): bool
    {
        $stored = $records->settings[LoginMethodSettings::key($method)] ?? null;

        return is_bool($stored) ? $stored : in_array($method, [LoginMethod::Password, LoginMethod::Passkey], true);
    }

    /** Whether some operator who is not locked still has a way to sign in in $new. */
    private function anOperatorGetsIn(Connection $new, AccessRecords $backup): bool
    {
        $operators = array_keys($this->operators($backup));
        if ($operators === []) {
            return false;
        }
        $state = AccessRecords::read($new);
        $methods = $this->methodsOn($state);
        $providers = $this->providersOn($state);
        foreach ($operators as $id) {
            $account = $state->accounts[$id] ?? null;
            if ($account !== null && ! $account['locked'] && $this->hasAWay($new, $state, $id, $methods, $providers)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<LoginMethod> */
    private function methodsOn(AccessRecords $records): array
    {
        return array_values(array_filter(LoginMethod::cases(), fn (LoginMethod $method): bool => $this->enabled($records, $method)));
    }

    /** @return list<int> */
    private function providersOn(AccessRecords $records): array
    {
        return array_keys(array_filter($records->providers, static fn (array $provider): bool => $provider['enabled']));
    }

    /**
     * Whether the account $id of $new can sign in with these methods and
     * providers. Locks are not asked here.
     *
     * @param  list<LoginMethod>  $methods
     * @param  list<int>  $providers
     */
    private function hasAWay(Connection $new, AccessRecords $records, int $id, array $methods, array $providers): bool
    {
        if (in_array(LoginMethod::Password, $methods, true) && ($records->accounts[$id]['password'] ?? null) !== null && ! $records->accounts[$id]['passwordOff']) {
            return true;
        }
        $schema = $new->getSchemaBuilder();
        // A way a recovery switched off is none (ADR-0037); SwitchedOffCarryOver has added the column.
        if (in_array(LoginMethod::Passkey, $methods, true) && $schema->hasTable('passkeys')
            && array_filter($records->passkeys, static fn (array $passkey): bool => $passkey['user'] === $id && ! $passkey['off']) !== []) {
            return true;
        }
        if (! $schema->hasTable('identities')) {
            return false;
        }
        foreach ($new->table('identities')->where('user_id', $id)->get() as $identity) {
            if (($identity->disabled_at ?? null) !== null) {
                continue;
            }
            // Bound by auto-link: every sign-in through it needs a factor the account holds itself.
            if (($identity->requires_own_factor ?? false) && ! $records->hasFactor($id)) {
                continue;
            }
            if ($this->identityWorks((string) $identity->method, (string) $identity->provider_key, $methods, $providers)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<LoginMethod>  $methods
     * @param  list<int>  $providers
     */
    private function identityWorks(string $method, string $providerKey, array $methods, array $providers): bool
    {
        if ($method === LoginMethod::Oidc->value) {
            return in_array($providerKey, array_map(static fn (int $id): string => 'oidc:'.$id, $providers), true);
        }
        if ($method === LoginMethod::Plex->value) {
            return in_array(LoginMethod::Plex, $methods, true);
        }
        if ($method !== LoginMethod::Header->value || ! in_array(LoginMethod::Header, $methods, true)) {
            return false;
        }
        try {
            $config = HeaderAuthConfig::fromConfig((array) config('tesserarr.header_auth'));
        } catch (HeaderAuthMisconfigured) {
            return false;
        }

        return $config->setupProblem() === null && $providerKey === $config->providerKey();
    }
}
