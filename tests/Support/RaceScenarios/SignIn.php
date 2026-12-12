<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support\RaceScenarios;

use App\Identity\PasswordSignIn;
use App\Models\User;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Hash;

/**
 * One password attempt (task 11, security review round 1). Arguments:
 * username of the account, login, password. Reports how many password
 * checks ran against the account's own hash: a hasher that counts them and
 * passes every call through (a spy on Hash::check). 0 means the attempt was
 * held back by the account limit and checked against the placeholder.
 */
final class SignIn implements RaceScenario
{
    public function run(array $arguments): mixed
    {
        [$username, $login, $password] = $arguments;
        $own = (string) User::query()->where('username', $username)->value('password');
        $spy = new class(Hash::getFacadeRoot(), $own) implements Hasher
        {
            public int $ownChecks = 0;

            public function __construct(private readonly Hasher $inner, private readonly string $own) {}

            public function info($hashedValue)
            {
                return $this->inner->info($hashedValue);
            }

            public function make(#[\SensitiveParameter] $value, array $options = [])
            {
                return $this->inner->make($value, $options);
            }

            public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
            {
                if ($hashedValue === $this->own) {
                    $this->ownChecks++;
                }

                return $this->inner->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->inner->needsRehash($hashedValue, $options);
            }
        };
        Hash::swap($spy);

        $source = '192.0.2.1'; // documentation range (RFC 5737)
        $user = app(PasswordSignIn::class)->attempt($login, $password, $source);

        return ['outcome' => $user === null ? 'refused' : 'signed in', 'own_checks' => $spy->ownChecks];
    }
}
