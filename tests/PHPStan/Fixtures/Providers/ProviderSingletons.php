<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture of ProviderSingletonsRule: the $singletons property of a provider.
// Analysed by PHPStan in the rule tests, never loaded.

namespace App\Fixtures\ProviderSingletons;

use Illuminate\Contracts\Auth\Guard;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

final class GreetsTheRequest
{
    public function __construct(private readonly Request $request) {}
}

final class KnowsTheUser
{
    public function __construct(private readonly Guard $guard) {}
}

final class Pure
{
    public function __construct(private readonly int $limit = 5) {}
}

final class ListsSingletons extends ServiceProvider
{
    public $singletons = [
        GreetsTheRequest::class,
        'greeter' => KnowsTheUser::class,
        Pure::class => Pure::class,
        'plain' => Pure::class,
        // worker-safe: the request is the immutable fixture request of this test
        KnowsTheUser::class => KnowsTheUser::class,
        'unknown' => 'Not\\A\\Class',
    ];
}

final class JustifiedProperty extends ServiceProvider
{
    // worker-safe: bound only in the console, where no request exists
    public $singletons = [GreetsTheRequest::class];
}

final class NotAProvider
{
    public $singletons = [GreetsTheRequest::class];
}

final class SharedDeclaration extends ServiceProvider
{
    public $singletons = [];

    public $bindings = [
        GreetsTheRequest::class => GreetsTheRequest::class,
    ];
}
