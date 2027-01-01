<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Identity;

use App\Models\User;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The session guard of the web interface (driver `host-session`). It differs from the framework's in one name:
 * with https the "remember me" cookie carries `__Host-`, like the session cookie (config/session.php). A browser
 * takes such a cookie only from this very host over https, so a neighbouring host cannot plant one that signs a
 * visitor into an account of its choice.
 */
final class HostSessionGuard extends SessionGuard
{
    public const DRIVER = 'host-session';

    /** As AuthManager::createSessionDriver builds the framework's guard. */
    public static function make(Application $app, AuthManager $auth, string $name): self
    {
        $config = $app->make('config');
        $guard = new self(
            $name,
            $auth->createUserProvider($config->get("auth.guards.{$name}.provider")) ?? throw new LogicException("The guard {$name} has no user provider."),
            $app->make('session.store'),
            rehashOnLogin: (bool) $config->get('hashing.rehash_on_login', true),
            timeboxDuration: (int) $config->get('auth.timebox_duration', 200000),
            hashKey: (string) $config->get('app.key'),
        );
        $guard->setCookieJar($app->make('cookie'));
        $guard->setDispatcher($app->make('events'));
        $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

        return $guard;
    }

    /**
     * The user a "remember me" cookie names, or null. As the framework's, but an account without a password (a passkey
     * account) is recalled too: its cookie carries the keyed hash of the empty text. Token and sign-in number are read
     * from the same row, so whatever ends the sign-ins ends the cookie; it proves no factor (viaRemember()).
     *
     * A cookie made while the account had a password does not match once it has none, and the other way round.
     *
     * @param  Recaller  $recaller
     * @return User|null
     */
    protected function userFromRecaller($recaller)
    {
        if (! $recaller->valid() || $this->recallAttempted) {
            return null;
        }
        $this->recallAttempted = true;
        $this->viaRemember = false;
        $user = $this->provider->retrieveByToken($recaller->id(), $recaller->token());
        // Three parts: a cookie without the hash is none.
        if (! $user instanceof User || count($recaller->segments()) < 3) {
            return null;
        }
        $password = (string) $user->getAuthPassword();
        $hash = (string) $recaller->hash();
        // The stored hash itself is what a cookie of an older framework carries; never compared where there is none.
        $this->viaRemember = hash_equals($this->hashPasswordForCookie($password), $hash)
            || ($password !== '' && hash_equals($password, $hash));

        return $this->viaRemember ? $user : null;
    }

    /** The name of the framework's guard: the key in the session does not change with the class. */
    public function getName(): string
    {
        return 'login_'.$this->name.'_'.sha1(SessionGuard::class); // nosemgrep: php.lang.security.weak-crypto.weak-crypto (the framework's cookie and session key names, not a secret)
    }

    /** Did this browser send a "remember me" of $user that still counts: was "keep me signed in" chosen? */
    public function remembers(User $user): bool
    {
        $recaller = $this->recaller();
        $token = (string) $user->getRememberToken();

        return $recaller !== null && $recaller->valid() && $token !== ''
            && hash_equals((string) $user->getAuthIdentifier(), (string) $recaller->id())
            && hash_equals($token, (string) $recaller->token());
    }

    /**
     * A new "remember me" for the signed-in browser, after a change of its account took the old one (ADR-0037).
     * No sign-in: no event, the session stays as it is.
     *
     * The cookie is handed out only once the change is committed: a change that is refused or rolled back leaves the
     * token as it was, and the browser keeps the cookie that matches it.
     */
    public function renewRemember(User $user): void
    {
        $this->cycleRememberToken($user);
        DB::afterCommit(fn () => $this->queueRecallerCookie($user));
    }

    /** replaceRemember() on the guard of the web interface, where it is this one. */
    public static function replaceRememberOf(StatefulGuard $guard, User $user): void
    {
        if ($guard instanceof self) {
            $guard->replaceRemember($user);
        }
    }

    /**
     * The account lost a second factor or a passkey: every "remember me" of it ends, so that the device that had it
     * does not stay signed in by the cookie alone. This browser gets a new one where it had one. Open sessions stay.
     */
    public function replaceRemember(User $user): void
    {
        if ($this->remembers($user)) {
            $this->renewRemember($user);

            return;
        }
        $this->cycleRememberToken($user);
    }

    public function getRecallerName(): string
    {
        return self::isHostOnly() ? '__Host-'.$this->plainRecallerName() : $this->plainRecallerName();
    }

    /** The name without the prefix: what an installation over http uses, and what one over https used before. */
    public function plainRecallerName(): string
    {
        return 'remember_'.$this->name.'_'.sha1(SessionGuard::class); // nosemgrep: php.lang.security.weak-crypto.weak-crypto (the framework's cookie and session key names, not a secret)
    }

    /** What `__Host-` asks of a cookie: Secure, the whole site, no domain. The cookies take these from the session. */
    public static function isHostOnly(): bool
    {
        return config('session.secure') === true && config('session.domain') === null && config('session.path') === '/';
    }
}
