<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PHPStan\Rules\Rule;
use Tests\PHPStan\Rules\Worker\ProviderSingletonsRule;
use Tests\PHPStan\Rules\Worker\SingletonRequestStateRule;

/**
 * @extends WorkerRuleTestCase<ProviderSingletonsRule>
 */
final class ProviderSingletonsRuleTest extends WorkerRuleTestCase
{
    /**
     * The configuration of the real gate: the rule is taken from the container,
     * so the test fails when tests/PHPStan/worker-safety.neon does not register it.
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [...parent::getAdditionalConfigFiles(), __DIR__.'/worker-safety-fixtures.neon'];
    }

    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(ProviderSingletonsRule::class);
    }

    /**
     * The list is complete: Pure, the unknown class, the entry with a worker-safe comment,
     * JustifiedProperty and NotAProvider produce nothing.
     */
    public function test_it_reports_listed_singletons_built_from_request_state(): void
    {
        $ns = 'App\Fixtures\ProviderSingletons\\';

        $this->analyse([__DIR__.'/../Fixtures/Providers/ProviderSingletons.php'], [
            [sprintf(SingletonRequestStateRule::MESSAGE, $ns.'GreetsTheRequest', 'constructor parameter $request: Illuminate\Http\Request'), 35],
            [sprintf(SingletonRequestStateRule::MESSAGE, 'greeter', 'constructor parameter $guard: Illuminate\Contracts\Auth\Guard'), 36],
        ]);
    }

    /**
     * `public $singletons = [], $bindings = [...]` is one declaration with two items;
     * the transient bindings are not singletons and are not reported.
     */
    public function test_it_reads_only_the_singletons_item_of_a_grouped_declaration(): void
    {
        $this->analyse([__DIR__.'/../Fixtures/Providers/GroupedProperties.php'], []);
    }
}
