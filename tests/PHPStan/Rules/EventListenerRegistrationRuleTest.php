<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PHPStan\Rules\Rule;
use Tests\PHPStan\Rules\Worker\EventListenerRegistrationRule;

/**
 * @extends WorkerRuleTestCase<EventListenerRegistrationRule>
 */
final class EventListenerRegistrationRuleTest extends WorkerRuleTestCase
{
    private const MESSAGE = 'Event listener registered with %s in %s: Octane does not reset the event dispatcher, so every call adds a listener that stays for every later request. Register listeners in register() or boot() of a class in App\Providers, or justify it with a @phpstan-ignore and a reason.';

    private const DEFERRED = 'App\Providers\Fixture\DeferredListenerProvider::boot() in a closure that runs later';

    /**
     * The configuration of the real gate: it registers the visitor that marks
     * calls in closures that run later. Without it the rule sees no such closure.
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [...parent::getAdditionalConfigFiles(), __DIR__.'/worker-safety-fixtures.neon'];
    }

    protected function getRule(): Rule
    {
        return new EventListenerRegistrationRule(['App\\'], []);
    }

    public function test_it_reports_listeners_registered_outside_a_service_provider(): void
    {
        $handle = 'App\Fixtures\Events\RemembersTheRequest::handle()';

        $this->analyse([__DIR__.'/../Fixtures/Events/Listeners.php'], [
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', $handle), 27],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::subscribe()', $handle), 28],
            [sprintf(self::MESSAGE, 'listen()', $handle), 29],
            [sprintf(self::MESSAGE, 'listen()', $handle), 30],
            // #133 (L2): the global alias of the facade.
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', 'App\Fixtures\Events\UsesTheAlias::handle()'), 42],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::subscribe()', 'App\Fixtures\Events\UsesTheAlias::handle()'), 43],
        ]);
    }

    public function test_it_lets_register_and_boot_of_a_provider_register_listeners(): void
    {
        $this->analyse([__DIR__.'/../Fixtures/Providers/EventServiceProvider.php'], [
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', 'App\Providers\Fixture\EventServiceProvider::later()'), 34],
            // #133 (L3): a closure stored for later runs on every event or resolution.
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', self::DEFERRED), 45],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::subscribe()', self::DEFERRED), 47],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', self::DEFERRED), 49],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', self::DEFERRED), 54],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', self::DEFERRED), 66],
        ]);
    }
}
