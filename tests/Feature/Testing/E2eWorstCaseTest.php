<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\User;
use App\Runtime\E2eImage;
use App\Testing\E2eWorstCaseController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

// The worst-case data of the phone rules (e2e/phone-worst.spec.ts) come from /_testing/worst-case. Like the sign-in
// route it exists only in the e2e image; these tests build that layout in a temporary directory, as E2eLoginTest does.

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/tesserarr-e2e-worst-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->root.'/routes');
    File::copy(base_path(E2eImage::ROUTES), $this->root.'/'.E2eImage::ROUTES);
    E2eImage::useRoot($this->root);
});

afterEach(function () {
    E2eImage::useRoot(null);
    File::deleteDirectory($this->root);
});

function bootE2eWorstCaseImage(string $root): void
{
    touch($root.'/'.E2eImage::MARKER);
    E2eImage::registerRoutes();
    Route::getRoutes()->refreshNameLookups();
}

it('does not register /_testing/worst-case without the marker of the e2e image', function () {
    E2eImage::registerRoutes();

    expect(Route::has('testing.worst-case'))->toBeFalse();
    $this->get('/_testing/worst-case')->assertNotFound();
    expect(User::query()->count())->toBe(0);
});

it('answers 404 when the marker disappears after the route was registered', function () {
    bootE2eWorstCaseImage($this->root);
    unlink($this->root.'/'.E2eImage::MARKER);

    $this->get('/_testing/worst-case')->assertNotFound();
    expect(User::query()->count())->toBe(0);
});

it('fills the instance with accounts, tokens, shares, satellites, invitations and an audit log', function () {
    bootE2eWorstCaseImage($this->root);

    $this->get('/_testing/worst-case')->assertCreated()->assertJson(['seeded' => true]);

    expect(User::query()->count())->toBe(E2eWorstCaseController::ACCOUNTS)
        ->and(DB::table('personal_access_tokens')->count())->toBe(E2eWorstCaseController::TOKENS)
        ->and(DB::table('media_shares')->count())->toBe(E2eWorstCaseController::SHARES)
        ->and(DB::table('satellites')->count())->toBe(E2eWorstCaseController::SATELLITES)
        ->and(DB::table('invitations')->count())->toBe(E2eWorstCaseController::INVITATIONS)
        ->and(DB::table('audit_entries')->count())->toBeGreaterThanOrEqual(E2eWorstCaseController::AUDIT_ENTRIES)
        // The first share has a read index and rules on some of its folders.
        ->and(DB::table('folder_index')->count())->toBe(E2eWorstCaseController::FOLDERS + 1)
        ->and(DB::table('grants')->count())->toBe(4);
    // The names are the worst of a real list: one is longer than 80 characters without a space, one is empty.
    $names = User::query()->pluck('display_name')->all();
    expect(max(array_map('mb_strlen', $names)))->toBeGreaterThan(80)
        ->and(in_array('', $names, true))->toBeTrue();
});

it('seeds once: the second call finds the data and adds nothing', function () {
    bootE2eWorstCaseImage($this->root);

    $this->get('/_testing/worst-case')->assertCreated();
    $this->get('/_testing/worst-case')->assertOk()->assertJson(['seeded' => false]);

    expect(User::query()->count())->toBe(E2eWorstCaseController::ACCOUNTS);
});

it('writes an audit entry only for an action that has a text', function () {
    bootE2eWorstCaseImage($this->root);

    $this->get('/_testing/worst-case')->assertCreated();

    $texts = json_decode((string) file_get_contents(lang_path('en.json')), true, 512, JSON_THROW_ON_ERROR);
    foreach (DB::table('audit_entries')->distinct()->pluck('action') as $action) {
        expect($texts)->toHaveKey('audit.action.'.$action);
    }
});
