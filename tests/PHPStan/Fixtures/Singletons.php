<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture of SingletonRequestStateRule: analysed by PHPStan in the rule
// tests, never loaded.

namespace App\Fixtures\Singletons;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

final class GreetsTheRequest
{
    public function __construct(private readonly Request $request) {}
}

final class KnowsTheUser
{
    public function __construct(private readonly Guard $guard) {}
}

final class Pure
{
    public function __construct(private readonly int $limit = 5) {}
}

final class TakesAString
{
    public function __construct(private readonly string $value) {}
}

final class KeepsTheContainer
{
    public function __construct(private readonly Container $container) {}
}

#[Singleton]
final class AttributeSingletonWithSession
{
    public function __construct(private readonly Store $session) {}
}

#[Scoped]
final class AttributeScopedWithSession
{
    public function __construct(private readonly Store $session) {}
}

#[Singleton]
final class AttributeSingletonPure
{
    public function __construct(private readonly Pure $pure) {}
}

final class Bindings extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GreetsTheRequest::class);
        $this->app->singleton('greeter', KnowsTheUser::class);
        $this->app->singleton(Pure::class);
        $this->app->singleton(TakesAString::class, fn (Application $app) => new TakesAString((string) config('app.name')));
        $this->app->singleton(TakesAString::class, fn () => new TakesAString((string) request()->ip()));
        $this->app->singleton(TakesAString::class, fn (Application $app) => new TakesAString((string) $app['request']->ip()));
        $this->app->singleton(TakesAString::class, fn (Application $app) => new TakesAString((string) Auth::id()));
        $this->app->singleton(TakesAString::class, fn (Application $app) => new TakesAString((string) $app->make(Repository::class)->get('app.name')));
        $this->app->singleton(TakesAString::class, fn (Request $request) => new TakesAString((string) $request->ip()));
        $this->app->singleton(KnowsTheUser::class, fn (Application $app) => new KnowsTheUser($app->make(Guard::class)));
        $this->app->singletonIf(GreetsTheRequest::class);
        App::singleton(GreetsTheRequest::class);

        $this->app->singleton(Pure::class, fn (Application $app) => new Pure($app->environment('testing') ? 1 : 5));
        $this->app->scoped(GreetsTheRequest::class);
        $this->app->bind(KnowsTheUser::class);
        $this->app->scoped(TakesAString::class, fn () => new TakesAString((string) request()->ip()));
        // worker-safe: built once at boot from the image's fixed APP_NAME, never written at runtime
        $this->app->singleton(TakesAString::class, fn () => new TakesAString((string) config('app.name')));
        $this->app->singleton(KeepsTheContainer::class);
        $this->app->singleton(TakesACallback::class, fn () => new TakesACallback(fn () => request()->user()));
        $this->app->singleton(TakesAString::class, fn () => new TakesAString((fn () => (string) request()->ip())()));
        $this->app->singleton(TakesAString::class, function () {
            $values = ['config' => 'fixed'];

            return new TakesAString($values['config']);
        });
        $this->app->singleton(TakesAString::class, fn () => new TakesAString((new FixedValues)->get('config')));
        $this->app->singleton(TakesAString::class, fn ($app) => new TakesAString((string) $app['request']->ip()));
    }
}

final class TakesACallback
{
    /**
     * @param  \Closure(): mixed  $resolve  called per use, never at construction
     */
    public function __construct(private readonly \Closure $resolve) {}
}

final class FixedValues
{
    public function get(string $key): string
    {
        return $key;
    }
}

// Gaps from #133 (L1): a closure that hands out a class whose constructor takes
// request state, and a container that is an untyped `$app`.
final class ReturnedClasses extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('built', function () {
            $greeter = new GreetsTheRequest(Request::createFromGlobals());

            return $greeter;
        });
        $this->app->singleton('resolved', fn (Application $app) => $app->make(GreetsTheRequest::class));
        $this->app->singleton('looked-up', function (Application $app) {
            $user = $app->make(KnowsTheUser::class);

            return $user;
        });
        $this->app->singleton('pure', function () {
            $pure = new Pure(3);

            return $pure;
        });
        $this->app->singleton('reassigned', function () {
            $service = new GreetsTheRequest(Request::createFromGlobals());
            $service = new Pure(3);

            return $service;
        });
        $this->app->singleton('not-returned', function () {
            $unused = new GreetsTheRequest(Request::createFromGlobals());

            return new Pure(3);
        });
        // worker-safe: the guard is the stateless factory of this fixture
        $this->app->singleton('justified', function () {
            $user = new KnowsTheUser(app(Guard::class));

            return $user;
        });
    }

    public function untyped($app): void
    {
        $app->singleton(GreetsTheRequest::class);
        $app->singletonIf('greeter', KnowsTheUser::class);
        $app->singleton(Pure::class);
        $app->scoped(GreetsTheRequest::class);
    }

    public function aliased(): void
    {
        \App::singleton(GreetsTheRequest::class);
        \App::scoped(GreetsTheRequest::class);
    }

    public function branches(): void
    {
        $this->app->singleton('early-return', function () {
            $service = new GreetsTheRequest(Request::createFromGlobals());
            if (random_int(0, 1) === 1) {
                return $service;
            }
            $service = new Pure(3);

            return $service;
        });
        $this->app->singleton('one-branch', function () {
            if (random_int(0, 1) === 1) {
                $service = new GreetsTheRequest(Request::createFromGlobals());
            } else {
                $service = new Pure(3);
            }

            return $service;
        });
        $this->app->singleton('replaced-in-every-branch', function () {
            $service = new GreetsTheRequest(Request::createFromGlobals());
            if (random_int(0, 1) === 1) {
                $service = new Pure(3);
            } else {
                $service = new Pure(4);
            }

            return $service;
        });
        $this->app->singleton('replaced-before-the-branch', function () {
            $service = new GreetsTheRequest(Request::createFromGlobals());
            $service = new Pure(3);
            if (random_int(0, 1) === 1) {
                $service = new Pure(4);
            }

            return $service;
        });
    }
}

final class NotAContainer
{
    public function singleton(string $name): void {}

    public function use(): void
    {
        $this->singleton(GreetsTheRequest::class);
    }
}
