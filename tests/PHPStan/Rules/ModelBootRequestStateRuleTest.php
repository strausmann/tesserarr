<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PHPStan\Rules\Rule;
use Tests\PHPStan\Rules\Worker\ModelBootRequestStateRule;

/**
 * @extends WorkerRuleTestCase<ModelBootRequestStateRule>
 */
final class ModelBootRequestStateRuleTest extends WorkerRuleTestCase
{
    private const BOOT = '%s reads request state (%s) in %s(), which runs once per worker: the value of the first request stays in every scope and listener it builds. Read it inside the closure, or justify it with a @phpstan-ignore and a reason.';

    private const SCOPE = 'Scope %s reads request state (%s) in its constructor, and a scope is built once in booted(). Read it in apply(), or justify it with a @phpstan-ignore and a reason.';

    protected function getRule(): Rule
    {
        return new ModelBootRequestStateRule($this->createReflectionProvider());
    }

    public function test_it_reports_request_state_read_while_a_model_boots(): void
    {
        $share = 'App\Fixtures\Models\Share';

        $this->analyse([__DIR__.'/../Fixtures/Models/Shares.php'], [
            [sprintf(self::BOOT, 'Model '.$share, 'session()', 'bootBelongsToTenant'), 24],
            [sprintf(self::BOOT, 'Model '.$share, 'auth()', 'booted'), 35],
            [sprintf(self::BOOT, 'Model '.$share, 'Illuminate\Support\Facades\Auth::id()', 'booted'), 38],
            [sprintf(self::BOOT, 'Model '.$share, 'Illuminate\Support\Facades\Request::ip()', 'boot'), 47],
            [sprintf(self::BOOT, 'Model '.$share, 'Illuminate\Support\Facades\Session::get()', 'boot'), 48],
            [sprintf(self::SCOPE, 'App\Fixtures\Models\OwnerScope', 'auth()'), 63],
        ]);
    }

    /**
     * #133 (L2): the global alias of a facade and a container lookup by name
     * read the same request state as `auth()` does. The lookups of `config`,
     * of an unrelated class and of `events` do not.
     */
    public function test_it_reports_global_aliases_and_container_lookups_of_request_state(): void
    {
        $aliased = 'App\Fixtures\Models\Aliases\Aliased';
        $facade = 'Illuminate\Support\Facades\\';

        $this->analyse([__DIR__.'/../Fixtures/Models/Aliases.php'], [
            [sprintf(self::BOOT, 'Model '.$aliased, $facade.'Auth::id()', 'booted'), 22],
            [sprintf(self::BOOT, 'Model '.$aliased, $facade.'Request::ip()', 'booted'), 23],
            [sprintf(self::BOOT, 'Model '.$aliased, $facade.'Session::get()', 'booted'), 24],
            [sprintf(self::BOOT, 'Model '.$aliased, "app('auth')", 'booted'), 25],
            [sprintf(self::BOOT, 'Model '.$aliased, "resolve('request')", 'booted'), 26],
            [sprintf(self::BOOT, 'Model '.$aliased, 'app(Illuminate\Contracts\Auth\Guard)', 'booted'), 27],
            [sprintf(self::BOOT, 'Model '.$aliased, "make('session')", 'booted'), 28],
            [sprintf(self::BOOT, 'Model '.$aliased, $facade."App::make('auth.driver')", 'booted'), 29],
            [sprintf(self::SCOPE, 'App\Fixtures\Models\Aliases\AliasedScope', "app('auth')"), 42],
        ]);
    }

    /**
     * The first review: the model rule reads the same ways as the singleton
     * rules (the locale, the cookie, the container by class or as an array).
     * The configuration, `app('log')` and a closure are fine.
     */
    public function test_it_reads_the_same_ways_as_the_singleton_rules(): void
    {
        $leaky = 'App\Fixtures\Models\MoreReads\Leaky';
        $facade = 'Illuminate\Support\Facades\\';

        $this->analyse([__DIR__.'/../Fixtures/Models/MoreReads.php'], [
            [sprintf(self::BOOT, 'Model '.$leaky, "make('request')", 'booted'), 27],
            [sprintf(self::BOOT, 'Model '.$leaky, "container['request']", 'booted'), 28],
            [sprintf(self::BOOT, 'Model '.$leaky, 'app(Illuminate\Contracts\Auth\Authenticatable)', 'booted'), 29],
            [sprintf(self::BOOT, 'Model '.$leaky, $facade.'App::getLocale()', 'booted'), 30],
            [sprintf(self::BOOT, 'Model '.$leaky, $facade.'Lang::getLocale()', 'booted'), 31],
            [sprintf(self::BOOT, 'Model '.$leaky, 'getLocale()', 'booted'), 32],
            [sprintf(self::BOOT, 'Model '.$leaky, $facade.'Cookie::get()', 'booted'), 33],
            [sprintf(self::BOOT, 'Model '.$leaky, 'trans()', 'booted'), 34],
        ]);
    }
}
