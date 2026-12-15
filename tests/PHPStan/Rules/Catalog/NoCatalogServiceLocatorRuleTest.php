<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\PHPStan\Rules\Catalog;

use PHPStan\Rules\Rule;
use Tests\PHPStan\Rules\WorkerRuleTestCase;

/**
 * @extends WorkerRuleTestCase<NoCatalogServiceLocatorRule>
 */
final class NoCatalogServiceLocatorRuleTest extends WorkerRuleTestCase
{
    private const SUFFIX = ' is not pulled out of the container by hand: take it as a constructor or action parameter, so that the callers test sees every way to the folders.';

    protected function getRule(): Rule
    {
        return new NoCatalogServiceLocatorRule(
            ['App\\Catalog\\GrantGate', 'App\\Catalog\\LevelBrowser', 'App\\Catalog\\FolderSearch', 'App\\Catalog\\BulkGrantAction'],
            ['App\\'],
        );
    }

    public function test_it_reports_a_guarded_class_pulled_from_the_container(): void
    {
        $this->analyse([__DIR__.'/../../Fixtures/Catalog/ServiceLocators.php'], [
            ['App\\Catalog\\GrantGate'.self::SUFFIX, 26],
            ['App\\Catalog\\LevelBrowser'.self::SUFFIX, 27],
            ['App\\Catalog\\FolderSearch'.self::SUFFIX, 28],
            ['App\\Catalog\\BulkGrantAction'.self::SUFFIX, 29],
            ['App\\Catalog\\GrantGate'.self::SUFFIX, 30],
        ]);
    }
}
