<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture of SingletonRequestStateRule (#133, review round 1): nullable and
// union constructor types, a class picked by a condition, singleton() in an
// arrow function, instance(), a first-class callable. Real leaks and harmless
// variants. Analysed by PHPStan in the rule tests, never loaded.

namespace App\Fixtures\SingletonGaps;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

final class NullableRequest
{
    public function __construct(private readonly ?Request $request) {}
}

final class UnionRequest
{
    public function __construct(public readonly ?Request $request = null) {}
}

final class OptionalGuard
{
    public function __construct(private readonly ?Guard $guard = null) {}
}

final class Plain
{
    public function __construct(private readonly ?int $limit = null) {}
}

final class OtherPlain {}

final class Bindings extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(NullableRequest::class);
        $this->app->singleton('union', UnionRequest::class);
        $this->app->singleton('optional', OptionalGuard::class);
        $this->app->singleton(Plain::class);
        $this->app->singleton('closure-param', fn (?Request $request) => new Plain);
        $this->app->singleton('closure-union', fn (Request|Guard|null $request) => new Plain);
        $this->app->singleton('new-nullable', fn () => new NullableRequest(null));
    }

    public function conditions(bool $flag): void
    {
        $this->app->singleton('ternary', fn () => $flag ? new Plain : new NullableRequest(null));
        $this->app->singleton('short-ternary', fn () => new Plain ?: new NullableRequest(null));
        $this->app->singleton('match', fn () => match ($flag) {
            true => new Plain,
            default => new NullableRequest(null),
        });
        $this->app->singleton('coalesce', fn () => $this->lookup() ?? new NullableRequest(null));
        $this->app->singleton('ternary-variable', function () use ($flag) {
            $service = $flag ? new Plain : new NullableRequest(null);

            return $service;
        });
        $this->app->singleton('tap', fn () => tap(new NullableRequest(null), fn () => null));
        $this->app->singleton('with', fn () => with(new NullableRequest(null)));
        $this->app->singleton('harmless-ternary', fn () => $flag ? new Plain : new OtherPlain);
        $this->app->singleton('harmless-match', fn () => match ($flag) {
            true => new Plain,
            default => new OtherPlain,
        });
        $this->app->singleton('with-callback', fn () => with(new Plain, fn () => new NullableRequest(null)));
        $this->app->singleton('with-parameter', fn (Application $app) => with($app->make(NullableRequest::class), fn ($service) => $service));
        $this->app->singleton('harmless-with-callback', fn () => with(new NullableRequest(null), fn () => new Plain));
        $this->app->singleton('harmless-tap', fn () => tap(new Plain, fn () => null));
    }

    public function switches(int $kind): void
    {
        $this->app->singleton('fall-through', function (Application $app) use ($kind) {
            $service = new Plain;
            switch ($kind) {
                case 0:
                    $service = new NullableRequest(null);
                case 1:
                    return $service;
                default:
                    return new Plain;
            }
        });
        $this->app->singleton('break-stops', function (Application $app) use ($kind) {
            $service = new Plain;
            switch ($kind) {
                case 0:
                    $service = new Plain;
                    break;
                case 1:
                    return $service;
            }

            return $service;
        });
    }

    public function loops(Application $app): void
    {
        $this->app->singleton('loop-carried', function (Application $app) {
            $service = new Plain;
            foreach ([false, true] as $done) {
                if ($done) {
                    return $service;
                }
                $service = new NullableRequest(null);
            }

            return new Plain;
        });
        $this->app->singleton('loop-plain', function (Application $app) {
            $service = new Plain;
            foreach ([false, true] as $done) {
                if ($done) {
                    return $service;
                }
                $service = new OtherPlain;
            }

            return new Plain;
        });
    }

    public function iterations(): void
    {
        $this->app->singleton('foreach-value', function (Application $app) {
            $service = new Plain;
            foreach ([new NullableRequest(null)] as $service) {
                return $service;
            }

            return new Plain;
        });
        $this->app->singleton('foreach-plain', function (Application $app) {
            $service = new NullableRequest(null);
            foreach ([new Plain] as $service) {
                return $service;
            }

            return new Plain;
        });
    }

    public function terminated(): void
    {
        $this->app->singleton('terminated-branch', function (Application $app) {
            $service = new Plain;
            if (random_int(0, 1) === 1) {
                $service = new NullableRequest(null);

                return new Plain;
            }

            return $service;
        });
        $this->app->singleton('open-branch', function (Application $app) {
            $service = new Plain;
            if (random_int(0, 1) === 1) {
                $service = new NullableRequest(null);
            }

            return $service;
        });
    }

    public function captured(): void
    {
        $this->app->singleton('with-captured', function (Application $app) {
            $service = $app->make(NullableRequest::class);

            return with(null, fn () => $service);
        });
        $this->app->singleton('with-captured-plain', function (Application $app) {
            $service = $app->make(Plain::class);

            return with(null, fn () => $service);
        });
    }

    public function facades(): void
    {
        $this->app->singleton('app-facade', fn () => \Illuminate\Support\Facades\App::make(NullableRequest::class));
        $this->app->singleton('app-alias', fn () => \App::make(NullableRequest::class));
        $this->app->singleton('app-facade-plain', fn () => \Illuminate\Support\Facades\App::make(Plain::class));
    }

    public function exceptions(): void
    {
        $this->app->singleton('catch-intermediate', function (Application $app) {
            $service = new Plain;
            try {
                $service = new NullableRequest(null);
                $this->lookup() ?? throw new \RuntimeException;
                $service = new Plain;
            } catch (\RuntimeException) {
                return $service;
            }

            return new Plain;
        });
        $this->app->singleton('catch-plain', function (Application $app) {
            $service = new Plain;
            try {
                $service = new OtherPlain;
                $this->lookup() ?? throw new \RuntimeException;
            } catch (\RuntimeException) {
                return $service;
            }

            return new Plain;
        });
    }

    public function nested(): void
    {
        $this->app->booted(fn () => $this->app->singleton('in-arrow', fn () => new NullableRequest(null)));
        $this->app->booted(fn () => $this->app->singleton('in-arrow-harmless', fn () => new Plain));
        $this->app->booted(function (): void {
            // worker-safe: this fixture's request is built from a fixed test double
            $this->app->singleton('justified', fn () => new NullableRequest(null));
        });
    }

    public function instances(Application $app): void
    {
        $app->instance('instance-class', new NullableRequest(null));
        $app->instance('instance-read', new Plain((int) request()->input('limit')));
        $app->instance('instance-plain', new Plain(3));
        $service = $app->make(NullableRequest::class);
        $app->instance('instance-variable', $service);
        $app->instance('instance-variable-plain', $app->make(Plain::class));
    }

    public function typed(Application $app, Authenticatable $user, Plain $plain): void
    {
        $app->instance('current-user', $user);
        $app->instance('typed-plain', $plain);
    }

    public function callable(): void
    {
        $bind = $this->app->singleton(...);
        $bind(Plain::class);
        \App::singleton(...);
        $this->app->singletonIf(...);
    }

    public function notAContainer(): void
    {
        $bag = new \ArrayObject;
        $bag->singleton('x', fn () => new NullableRequest(null));
    }

    private function lookup(): ?object
    {
        return null;
    }
}
