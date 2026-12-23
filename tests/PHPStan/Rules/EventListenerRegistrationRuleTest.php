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

    /**
     * #133 (L3, review): map() and filter() run the callback at once on an
     * eager collection and later on a LazyCollection, so only a chain that
     * starts at collect() or Collection counts. each() runs at once on both.
     * Lines 26 to 29 and 34 of the fixture are fine (each() runs
     * at once on every collection); lines 31 to 33, 35 and 36 are not.
     */
    public function test_it_treats_a_lazy_or_unknown_collection_callback_as_running_later(): void
    {
        $where = 'App\Providers\Fixture\CollectionListenerProvider::boot() in a closure that runs later';

        $this->analyse([__DIR__.'/../Fixtures/Providers/CollectionListeners.php'], [
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', $where), 31],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', $where), 32],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', $where), 33],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', $where), 35],
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', $where), 36],
        ]);
    }

    /**
     * The first review: PHP's sort and walk functions and the eager helpers
     * `Arr::...` and `Collection::times()` run their callback at once. Only the
     * stored closure of `resolving()` is reported.
     */
    public function test_it_lets_eager_functions_and_helpers_run_their_callback_at_boot(): void
    {
        $this->analyse([__DIR__.'/../Fixtures/Providers/ImmediateCallbacks.php'], [
            [sprintf(self::MESSAGE, 'Illuminate\Support\Facades\Event::listen()', 'App\Providers\Fixture\ImmediateCallbackProvider::boot() in a closure that runs later'), 31],
            [sprintf(self::MESSAGE, 'Illuminate\\Support\\Facades\\Event::listen()', 'App\\Providers\\Fixture\\ImmediateCallbackProvider::boot() in a closure that runs later'), 32],
            [sprintf(self::MESSAGE, 'Illuminate\\Support\\Facades\\Event::listen()', 'App\\Providers\\Fixture\\ImmediateCallbackProvider::boot() in a closure that runs later'), 33],
            [sprintf(self::MESSAGE, 'Illuminate\\Support\\Facades\\Event::listen()', 'App\\Providers\\Fixture\\ImmediateCallbackProvider::boot() in a closure that runs later'), 34],
        ]);
    }
}
