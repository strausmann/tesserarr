<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The form made by hand follows the same rules as the import from Plex (task 22b): no system folder and no folder of
| Tesserarr, the optional allowed roots, and one folder is the root of one share only (an overlap is allowed). A share
| that exists on a path that is forbidden today stays, and the list says so.
*/

function manualPost(string $name, string $root): TestResponse
{
    auth()->forgetGuards();

    return test()->actingAs(User::factory()->operator()->create())->post('/media-shares', ['name' => $name, 'site_type' => 'central', 'root_path' => $root]);
}

it('refuses / and a system folder in the manual form', function (string $path) {
    manualPost('System', $path)->assertSessionHasErrors('root_path');

    expect(MediaShare::query()->count())->toBe(0);
})->with(['/', '/etc', '/usr/share', '/var', '/proc', '/root']);

it('does not repeat the path or the file system answer in the refusal', function () {
    $response = manualPost('System', '/etc');
    $response->assertSessionHasErrors('root_path');

    expect(json_encode(session('errors')->get('root_path')))->not->toContain('etc')->not->toContain('Permission');
});

it('refuses the application, storage and backup paths in the manual form', function () {
    foreach ([base_path(), storage_path('app'), database_path(), config('tesserarr.backup.dir')] as $path) {
        manualPost('Tesserarr', (string) $path)->assertSessionHasErrors('root_path');
    }

    expect(MediaShare::query()->count())->toBe(0);
});

it('refuses a manual root that resolves through a symlink to a system folder', function () {
    $link = mediaShareRoot().'/to-etc';
    symlink('/etc', $link);

    manualPost('Linked', $link)->assertSessionHasErrors('root_path');

    expect(MediaShare::query()->count())->toBe(0);
});

it('refuses a manual root equal to the real path of an existing central share', function () {
    $folder = mediaShareRoot('Movies');
    $link = dirname($folder).'/movies-link';
    symlink($folder, $link);
    manualPost('First', $folder)->assertSessionHasNoErrors();

    // The same folder, named by its path and through a link: one folder, one share.
    manualPost('Second', $folder)->assertSessionHasErrors('root_path');
    manualPost('Third', $link)->assertSessionHasErrors('root_path');

    expect(MediaShare::query()->count())->toBe(1);
});

it('says after creating a share that its folder lies in or above another one, through a link too', function () {
    $outer = mediaShareRoot();
    $inner = $outer.'/Movies';
    mkdir($inner);
    $link = dirname($outer).'/link-'.basename($outer);
    symlink($inner, $link);
    manualPost('Outer', $outer)->assertSessionHasNoErrors()->assertInertiaFlash('toast.type', 'success');

    manualPost('Inner', $link)->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.type', 'warning')
        ->assertInertiaFlash('toast.message', __('media_shares.created_overlapping', ['name' => 'Inner', 'other' => 'Outer']));
});

it('gives the form the folders of the existing shares for its hint', function () {
    $folder = mediaShareRoot('Films');
    manualPost('Films', $folder)->assertSessionHasNoErrors();

    test()->actingAs(User::factory()->operator()->create())->get('/media-shares/new')
        ->assertInertia(fn (Assert $page) => $page->where('shares', [['name' => 'Films', 'root_path' => realpath($folder)]]));
});

it('still allows a manual root that overlaps an existing share', function () {
    $outer = mediaShareRoot();
    $inner = $outer.'/Movies';
    mkdir($inner);
    manualPost('Inner', $inner)->assertSessionHasNoErrors();

    manualPost('Outer', $outer)->assertSessionHasNoErrors();

    expect(MediaShare::query()->count())->toBe(2);
});

it('refuses a manual root outside the configured allowed roots and allows any when none are configured', function () {
    $folder = mediaShareRoot('Movies');
    config(['tesserarr.share_roots' => '/srv/allowed-only']);
    manualPost('Outside', $folder)->assertSessionHasErrors('root_path');

    config(['tesserarr.share_roots' => dirname($folder)]);
    manualPost('Inside', $folder)->assertSessionHasNoErrors();

    config(['tesserarr.share_roots' => null]);
    manualPost('Anywhere', mediaShareRoot('Other'))->assertSessionHasNoErrors();

    expect(MediaShare::query()->pluck('name')->sort()->values()->all())->toBe(['Anywhere', 'Inside']);
});

it('stores the real path of a manual root, not the text that was typed', function () {
    $folder = mediaShareRoot('Movies');
    $link = dirname($folder).'/movies-link';
    symlink($folder, $link);

    manualPost('Linked', $link)->assertSessionHasNoErrors();

    expect(MediaShare::query()->sole()->root_path)->toBe($folder);
});

it('marks an existing share on a now forbidden path without removing it', function () {
    MediaShare::query()->create(['name' => 'Old', 'site_type' => 'central', 'root_path' => '/etc/ssh']);
    MediaShare::query()->create(['name' => 'Fine', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    auth()->forgetGuards();

    $shares = test()->actingAs(User::factory()->operator()->create())->get('/media-shares')->inertiaProps('shares');

    expect(collect($shares)->pluck('forbidden', 'name')->all())->toBe(['Fine' => false, 'Old' => true])
        ->and(MediaShare::query()->count())->toBe(2);
});

it('goes back to the guided setup after a share made by hand when the page was opened from it', function () {
    $operator = User::factory()->operator()->create();

    test()->actingAs($operator)
        ->post('/media-shares', ['name' => 'Setup share', 'site_type' => 'central', 'root_path' => mediaShareRoot('Setup'), 'return' => '/first-run'])
        ->assertRedirect('/first-run');

    expect(MediaShare::query()->where('name', 'Setup share')->exists())->toBeTrue();
});

it('ignores a return address that is not a path of this application', function (string $return) {
    $operator = User::factory()->operator()->create();

    test()->actingAs($operator)
        ->post('/media-shares', ['name' => 'Evil return', 'site_type' => 'central', 'root_path' => mediaShareRoot('Evil'), 'return' => $return])
        ->assertRedirect('/media-shares');
})->with(['//evil.example', 'https://evil.example/', '/\\evil.example']);
