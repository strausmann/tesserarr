<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture of EventListenerRegistrationRule (#133, L3): a collection callback
// registers a listener at boot only when the collection is eager. Analysed by
// PHPStan in the rule tests, never loaded.

namespace App\Providers\Fixture;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\ServiceProvider;

final class CollectionListenerProvider extends ServiceProvider
{
    /**
     * @param  Collection<int, string>  $events
     */
    public function boot(Collection $events): void
    {
        collect(['a'])->map(fn (string $event) => Event::listen($event, fn () => null));
        Collection::make(['a'])->filter(fn (string $event) => Event::listen($event, fn () => null));
        collect(['a'])->each(fn (string $event) => Event::listen($event, fn () => null));
        $events->each(fn (string $event) => Event::listen($event, fn () => null));

        $events->map(fn (string $event) => Event::listen($event, fn () => null));
        collect(['a'])->lazy()->map(fn (string $event) => Event::listen($event, fn () => null));
        LazyCollection::make(['a'])->filter(fn (string $event) => Event::listen($event, fn () => null));
        collect(['a'])->lazy()->each(fn (string $event) => Event::listen($event, fn () => null));
        $this->lazyEvents()->map(fn (string $event) => Event::listen($event, fn () => null));
        lazy_events()->map(fn (string $event) => Event::listen($event, fn () => null));
    }

    /**
     * @return LazyCollection<int, string>
     */
    private function lazyEvents(): LazyCollection
    {
        return LazyCollection::make(['a']);
    }
}
