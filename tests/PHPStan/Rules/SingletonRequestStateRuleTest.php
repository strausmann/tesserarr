<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PHPStan\Rules\Rule;
use Tests\PHPStan\Rules\Worker\SingletonRequestStateRule;

/**
 * @extends WorkerRuleTestCase<SingletonRequestStateRule>
 */
final class SingletonRequestStateRuleTest extends WorkerRuleTestCase
{
    private const MESSAGE = 'Singleton %s is built from request state (%s). The value of the first request stays for every later request in worker mode. Bind it with scoped() or read the value per call, or justify it with a "worker-safe: <reason>" comment.';

    /**
     * The configuration of the real gate: it registers the visitor that hands a
     * statement's `worker-safe:` comment to the call in it.
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [...parent::getAdditionalConfigFiles(), __DIR__.'/worker-safety-fixtures.neon'];
    }

    protected function getRule(): Rule
    {
        return new SingletonRequestStateRule($this->createReflectionProvider());
    }

    public function test_it_reports_singletons_built_from_request_state(): void
    {
        $this->analyse([__DIR__.'/../Fixtures/Singletons.php'], [
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\GreetsTheRequest', 'constructor parameter $request: Illuminate\Http\Request'), 72],
            [sprintf(self::MESSAGE, 'greeter', 'constructor parameter $guard: Illuminate\Contracts\Auth\Guard'), 73],
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\TakesAString', 'config()'), 75],
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\TakesAString', 'request()'), 76],
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\TakesAString', '$app[\'request\']'), 77],
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\TakesAString', 'Illuminate\Support\Facades\Auth::id()'), 78],
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\TakesAString', 'make(Illuminate\Contracts\Config\Repository)'), 79],
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\TakesAString', 'closure parameter $request: Illuminate\Http\Request'), 80],
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\KnowsTheUser', 'make(Illuminate\Contracts\Auth\Guard)'), 81],
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\GreetsTheRequest', 'constructor parameter $request: Illuminate\Http\Request'), 82],
            [sprintf(self::MESSAGE, 'App\\Fixtures\\Singletons\GreetsTheRequest', 'constructor parameter $request: Illuminate\Http\Request'), 83],
            [sprintf(self::MESSAGE, 'App\Fixtures\Singletons\KeepsTheContainer', 'constructor parameter $container: Illuminate\Contracts\Container\Container'), 91],
            [sprintf(self::MESSAGE, 'App\Fixtures\Singletons\TakesAString', 'request()'), 93],
            [sprintf(self::MESSAGE, 'App\Fixtures\Singletons\TakesAString', '$app[\'request\']'), 100],
            // L1: what the closure hands out, an untyped $app, the alias of the App facade.
            [sprintf(self::MESSAGE, 'built', 'the closure returns App\Fixtures\Singletons\GreetsTheRequest, constructor parameter $request: Illuminate\Http\Request'), 126],
            [sprintf(self::MESSAGE, 'resolved', 'the closure returns App\Fixtures\Singletons\GreetsTheRequest, constructor parameter $request: Illuminate\Http\Request'), 131],
            [sprintf(self::MESSAGE, 'looked-up', 'the closure returns App\Fixtures\Singletons\KnowsTheUser, constructor parameter $guard: Illuminate\Contracts\Auth\Guard'), 132],
            [sprintf(self::MESSAGE, 'App\Fixtures\Singletons\GreetsTheRequest', 'constructor parameter $request: Illuminate\Http\Request'), 163],
            [sprintf(self::MESSAGE, 'greeter', 'constructor parameter $guard: Illuminate\Contracts\Auth\Guard'), 164],
            [sprintf(self::MESSAGE, 'App\Fixtures\Singletons\GreetsTheRequest', 'constructor parameter $request: Illuminate\Http\Request'), 171],
            // The assignments are followed per return statement and merged over branches.
            [sprintf(self::MESSAGE, 'early-return', 'the closure returns App\Fixtures\Singletons\GreetsTheRequest, constructor parameter $request: Illuminate\Http\Request'), 177],
            [sprintf(self::MESSAGE, 'one-branch', 'the closure returns App\Fixtures\Singletons\GreetsTheRequest, constructor parameter $request: Illuminate\Http\Request'), 186],
        ]);
    }

    /**
     * The first review: nullable and union constructor types, a class picked by a
     * condition (`?:`, `??`, ternary, `match`, `tap()`, `with()`), singleton() in an
     * arrow function, instance(). Not reported, and not a crash: the plain
     * variants, a justified binding, a first-class callable and an unrelated object.
     */
    public function test_it_reports_the_variants_the_first_review_found(): void
    {
        $ns = 'App\Fixtures\SingletonGaps\\';
        $request = 'constructor parameter $request: Illuminate\Http\Request';
        $returns = fn (string $class, string $finding): string => sprintf('the closure returns %s%s, %s', $ns, $class, $finding);

        $this->analyse([__DIR__.'/../Fixtures/SingletonGaps.php'], [
            [sprintf(self::MESSAGE, $ns.'NullableRequest', $request), 47],
            [sprintf(self::MESSAGE, 'union', $request), 48],
            [sprintf(self::MESSAGE, 'optional', 'constructor parameter $guard: Illuminate\Contracts\Auth\Guard'), 49],
            [sprintf(self::MESSAGE, 'closure-param', 'closure parameter $request: Illuminate\Http\Request'), 51],
            [sprintf(self::MESSAGE, 'closure-union', 'closure parameter $request: Illuminate\Contracts\Auth\Guard'), 52],
            [sprintf(self::MESSAGE, 'closure-union', 'closure parameter $request: Illuminate\Http\Request'), 52],
            [sprintf(self::MESSAGE, 'new-nullable', $returns('NullableRequest', $request)), 53],
            [sprintf(self::MESSAGE, 'ternary', $returns('NullableRequest', $request)), 58],
            [sprintf(self::MESSAGE, 'short-ternary', $returns('NullableRequest', $request)), 59],
            [sprintf(self::MESSAGE, 'match', $returns('NullableRequest', $request)), 60],
            [sprintf(self::MESSAGE, 'coalesce', $returns('NullableRequest', $request)), 64],
            [sprintf(self::MESSAGE, 'ternary-variable', $returns('NullableRequest', $request)), 65],
            [sprintf(self::MESSAGE, 'tap', $returns('NullableRequest', $request)), 70],
            [sprintf(self::MESSAGE, 'with', $returns('NullableRequest', $request)), 71],
            [sprintf(self::MESSAGE, 'with-callback', $returns('NullableRequest', $request)), 77],
            [sprintf(self::MESSAGE, 'with-parameter', $returns('NullableRequest', $request)), 78],
            [sprintf(self::MESSAGE, 'fall-through', $returns('NullableRequest', $request)), 85],
            [sprintf(self::MESSAGE, 'loop-carried', $returns('NullableRequest', $request)), 112],
            [sprintf(self::MESSAGE, 'foreach-value', $returns('NullableRequest', $request)), 138],
            [sprintf(self::MESSAGE, 'open-branch', $returns('NullableRequest', $request)), 168],
            [sprintf(self::MESSAGE, 'with-captured', $returns('NullableRequest', $request)), 180],
            [sprintf(self::MESSAGE, 'app-facade', $returns('NullableRequest', $request)), 194],
            [sprintf(self::MESSAGE, 'app-alias', $returns('NullableRequest', $request)), 195],
            [sprintf(self::MESSAGE, 'catch-intermediate', $returns('NullableRequest', $request)), 201],
            [sprintf(self::MESSAGE, 'in-arrow', $returns('NullableRequest', $request)), 228],
            [sprintf(self::MESSAGE, 'instance-class', $request), 238],
            [sprintf(self::MESSAGE, 'instance-read', 'request()'), 239],
            [sprintf(self::MESSAGE, 'instance-variable', $request), 242],
            [sprintf(self::MESSAGE, 'current-user', 'the instance is of the request-state type Illuminate\\Contracts\\Auth\\Authenticatable'), 248],
        ]);
    }
}
