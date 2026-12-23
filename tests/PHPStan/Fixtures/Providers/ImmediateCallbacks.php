<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture of EventListenerRegistrationRule (#133, review round 1): callbacks
// that PHP and Laravel run at once register a listener at boot; the last call
// stores its closure and does not. Analysed by PHPStan in the rule tests, never loaded.

namespace App\Providers\Fixture;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ImmediateCallbackProvider extends ServiceProvider
{
    /**
     * @param  list<string>  $events
     */
    public function boot(array $events): void
    {
        usort($events, fn (string $a, string $b) => Event::listen($a, fn () => null) <=> 0);
        array_walk_recursive($events, fn (string $event) => Event::listen($event, fn () => null));
        Arr::map($events, fn (string $event) => Event::listen($event, fn () => null));
        Arr::first($events, fn (string $event) => Event::listen($event, fn () => null));
        Collection::times(2, fn () => Event::listen('a', fn () => null));
        $this->app->resolving('x', fn () => Event::listen('a', fn () => null));
        tap(fn () => Event::listen('a', fn () => null), fn () => null);
        $stored = (fn () => Event::listen('a', fn () => null))(...);
        Collection::macro('registerListener', fn () => Event::listen('a', fn () => null));
    }
}
