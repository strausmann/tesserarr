<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture: a service provider registers listeners once per worker, in
// register() or boot(). Anywhere else in a provider it is still refused.

namespace App\Providers\Fixture;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class EventServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Event::listen('shares.changed', fn () => null);
    }

    public function boot(): void
    {
        $this->app['events']->listen('shares.changed', fn () => null);
        $this->app->booted(function (): void {
            Event::listen('shares.changed', fn () => null);
        });
    }

    public function later(): void
    {
        Event::listen('shares.changed', fn () => null);
    }
}

// Gap from #133 (L3): a closure that is stored for later runs on every event
// or resolution, so a listener registered in it is added again each time.
final class DeferredListenerProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen('shares.changed', function (): void {
            Event::listen('shares.deleted', fn () => null);
        });
        Event::listen('shares.changed', fn () => Event::subscribe(self::class));
        $this->app->resolving('events', function (): void {
            Event::listen('shares.changed', fn () => null);
        });
        $this->app->booted(function (): void {
            Event::listen('shares.changed', fn () => null);
            Event::listen('shares.created', function (): void {
                Event::listen('shares.deleted', fn () => null);
            });
        });
        $this->app->booting(fn (Application $app) => $app['events']->listen('shares.changed', fn () => null));
        array_map(fn (string $event) => Event::listen($event, fn () => null), ['shares.changed']);
        collect(['shares.changed'])->each(function (string $event): void {
            Event::listen($event, fn () => null);
        });
        (function (): void {
            Event::listen('shares.changed', fn () => null);
        })();
        $store = function (): void {
            Event::listen('shares.changed', fn () => null);
        };
    }
}
