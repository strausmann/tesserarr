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
 * (ADR-0034). A method or provider switched off or removed since the backup is
 * switched off again, unless exactly that would leave no active operator who
 * can sign in; then it stays on with a warning. A second factor rule that the
 * backup loosens is reported, not changed.
 */
final class SignInCarryOver
{
    public function apply(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): void
    {
        $off = $this->switchOffProviders($new, $backup, $now, $result);
        $off += $this->switchOffMethods($new, $backup, $now, $result);
        if ($off > 0 && ! $this->anOperatorGetsIn($new, $backup)) {
            $result->wayBack = $this->wayBack($new, $backup);
        }
        $this->reportLoosened($backup, $now, $result);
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
            $current = $this->same($now, $id, $provider);
            if (! $provider['enabled'] || ($current !== null && $current['enabled'])) {
                continue;
            }
            $what = sprintf('sign-in provider #%d "%s"', $id, $provider['name']);
            $set = static fn (bool $enabled) => fn () => $new->table('oidc_providers')->where('id', $id)->update(['enabled' => $enabled]);
            if ($this->switchOff($new, $backup, $set(false), $set(true))) {
                $result->switchedOff[] = $what;
                $result->providersOff[] = $id;
                $off++;
            } else {
                $result->keptOn[] = $what;
            }
        }

        return $off;
    }

    /** @return int how many were switched off */
    private function switchOffMethods(Connection $new, AccessRecords $backup, AccessRecords $now, CarryOverResult $result): int
    {
        $off = 0;
        // What is weighed last is what stays when it is the last way: the ways
        // through somebody else first, the account's own passkey last.
        foreach ([LoginMethod::Oidc, LoginMethod::Header, LoginMethod::Plex, LoginMethod::Password, LoginMethod::Passkey] as $method) {
            if (! $this->enabled($backup, $method) || $this->enabled($now, $method)) {
                continue;
            }
            $what = 'sign-in method '.$method->value;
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
        // A recovery link sets a password or a passkey: with both off it needs the password switched on.
        $own = $this->enabled($state, LoginMethod::Password) || $this->enabled($state, LoginMethod::Passkey);

        return sprintf('tesserarr:invite:recovery --id=%d%s', $id, $own ? '' : ' --enable-password');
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
        $schema = $new->getSchemaBuilder();
        foreach ($operators as $id) {
            $account = $state->accounts[$id] ?? null;
            if ($account === null || $account['locked']) {
                continue;
            }
            if ($account['password'] !== null && $this->enabled($state, LoginMethod::Password)) {
                return true;
            }
            if ($this->enabled($state, LoginMethod::Passkey) && $schema->hasTable('passkeys') && $new->table('passkeys')->where('user_id', $id)->exists()) {
                return true;
            }
            if (! $schema->hasTable('identities')) {
                continue;
            }
            foreach ($new->table('identities')->where('user_id', $id)->get(['method', 'provider_key']) as $identity) {
                if ($this->identityWorks($state, (string) $identity->method, (string) $identity->provider_key)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function identityWorks(AccessRecords $state, string $method, string $providerKey): bool
    {
        if ($method === LoginMethod::Oidc->value) {
            foreach ($state->providers as $id => $provider) {
                if ($providerKey === 'oidc:'.$id) {
                    return $provider['enabled'];
                }
            }

            return false;
        }
        if ($method === LoginMethod::Plex->value) {
            return $this->enabled($state, LoginMethod::Plex);
        }
        if ($method !== LoginMethod::Header->value || ! $this->enabled($state, LoginMethod::Header)) {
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
