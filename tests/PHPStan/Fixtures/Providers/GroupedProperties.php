<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture of ProviderSingletonsRule: two properties in ONE declaration. Pint would split
// it into two (single_class_element_per_statement), so pint.json leaves this file alone.
// Analysed by PHPStan in the rule tests, never loaded.

namespace App\Fixtures\Providers\Grouped;

use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

final class GreetsTheRequest
{
    public function __construct(public readonly Request $request) {}
}

final class SharedDeclaration extends ServiceProvider
{
    public $singletons = [];

    public $bindings = [
        GreetsTheRequest::class => GreetsTheRequest::class,
    ];
}
