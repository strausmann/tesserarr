<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Fixture of NoCatalogServiceLocatorRule: analysed by PHPStan in the rule tests,
// never loaded.

namespace App\Fixtures\Catalog;

use App\Catalog\BulkGrantAction;
use App\Catalog\FolderSearch;
use App\Catalog\GrantGate;
use App\Catalog\LevelBrowser;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\App;

final class ServiceLocators
{
    public function __construct(private readonly Container $container, private readonly LevelBrowser $browser) {}

    public function pulled(): void
    {
        app(GrantGate::class);
        resolve(LevelBrowser::class);
        App::make(FolderSearch::class);
        $this->container->make(BulkGrantAction::class);
        app()->make('App\Catalog\GrantGate');
    }

    public function fine(): void
    {
        app(\stdClass::class);
        resolve('config');
        $this->container->make(\ArrayObject::class);
        $this->browser->toString();
    }
}
