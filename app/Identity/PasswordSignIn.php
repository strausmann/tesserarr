<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Concurrency\ConcurrencyBarrier;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;

/**
 * One password attempt (task 11, Spec 16.16), without the timebox around it
 * (FortifyServiceProvider): the account the name means, the count of the
 * attempt (AccountThrottle, before the check), then exactly one password
 * check: the account's hash, or the placeholder of the same cost when no
 * account matches, it has no password, or its limit is reached. Null for
 * every failure, a locked account included.
 */
final class PasswordSignIn
{
    public function __construct(
        private readonly LoginResolver $resolver,
        private readonly AccountThrottle $throttle,
        private readonly PlaceholderHash $placeholder,
        private readonly ConcurrencyBarrier $barrier,
        private readonly SignInPausedNotice $notice,
        private readonly DisabledSignIns $disabled,
    ) {}

    public function attempt(string $login, string $password, string $ip): ?User
    {
        $user = $this->resolver->resolve($login);
        $window = AccountThrottle::window();
        // Tests release parallel attempts here, just before they are counted.
        $this->barrier->reached('sign-in.count');
        $open = $this->throttle->admit($user, $login, $ip, $window) && $user !== null && $user->password !== null;
        $matches = Hash::check($password, $open ? (string) $user->password : $this->placeholder->value());

        if ($open && $matches && $user->locked_at === null) {
            // Said only to whoever has the right password.
            if ($this->disabled->password($user)) {
                throw ValidationException::withMessages([Fortify::username() => __('auth.way_disabled')]);
            }
            $this->throttle->succeeded($user, $login, $ip, $window);

            return $user;
        }
        // A known account that has used up its hour: its holder is told once
        // per window, from the queue, so the answer here stays the same.
        if ($user !== null && $this->throttle->failures($user, $login, $window) >= AccountThrottle::PER_HOUR
            && $this->throttle->firstPause($user, $login, $window)) {
            $this->notice->send($user, AccountThrottle::windowEnds($window));
        }

        return null;
    }
}
