<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Runtime\E2eImage;
use App\Satellites\Satellite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

// The start page and the status page are checked in the browser with a satellite that has just reported
// (/_testing/satellite). Like the other test routes it exists only in the e2e image.

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/tesserarr-e2e-satellite-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->root.'/routes');
    File::copy(base_path(E2eImage::ROUTES), $this->root.'/'.E2eImage::ROUTES);
    E2eImage::useRoot($this->root);
});

afterEach(function () {
    E2eImage::useRoot(null);
    File::deleteDirectory($this->root);
});

it('does not register /_testing/satellite without the marker of the e2e image', function () {
    E2eImage::registerRoutes();

    expect(Route::has('testing.satellite'))->toBeFalse();
    $this->get('/_testing/satellite')->assertNotFound();
    expect(Satellite::query()->count())->toBe(0);
});

it('makes the satellite Keller, online, and makes it again without a second one or a token', function () {
    touch($this->root.'/'.E2eImage::MARKER);
    E2eImage::registerRoutes();
    Route::getRoutes()->refreshNameLookups();

    $first = $this->get('/_testing/satellite')->assertOk()->json('id');
    Satellite::query()->whereKey($first)->update(['last_seen_at' => now()->subDay()]);
    $second = $this->get('/_testing/satellite')->assertOk()->json('id');

    expect($second)->toBe($first)->and(Satellite::query()->count())->toBe(1);
    $row = Satellite::query()->findOrFail($first);
    expect($row->name)->toBe('Keller')->and($row->last_seen_at->diffInSeconds(now(), true))->toBeLessThan(30);
});
