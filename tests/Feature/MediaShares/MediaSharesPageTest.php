<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Roles;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The media shares page (task 17, Shares.dc.html, "Medienfreigaben"):
| `shares.manage`; a root folder must be readable when it is saved; the root
| is not changed afterwards; every change is audited; the path mappings are
| never part of the page.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->actingAs($this->operator);
});

function postShare(array $overrides = []): array
{
    return ['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot(), ...$overrides];
}

it('lists the shares with name, place and whether the root can be read', function () {
    $root = mediaShareRoot();
    MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => $root]);
    MediaShare::query()->create(['name' => 'Gone', 'site_type' => 'central', 'root_path' => '/srv/does-not-exist']);

    $this->get(route('media-shares.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/MediaShares')
        ->has('shares', 2)
        ->where('shares.0.name', 'Gone')
        ->where('shares.0.readable', false)
        ->where('shares.1.name', 'Series')
        ->where('shares.1.root_path', $root)
        ->where('shares.1.readable', true)
        ->where('shares.1.site_type', 'central'));
});

it('shows an empty list for a fresh instance', function () {
    $this->get(route('media-shares.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('shares', []));
});

it('never puts the path mappings into the page', function () {
    MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot(), 'path_mappings' => [['from' => '/srv/a', 'to' => '/plex-view/zz9']]]);

    $response = $this->get(route('media-shares.index'))->assertOk();

    $response->assertInertia(fn (Assert $page) => $page->missing('shares.0.path_mappings')->missing('path_mappings'));
    // Not in the props, and not anywhere else in the document either.
    expect($response->getContent())->not->toContain('path_mappings')->not->toContain('plex-view/zz9');
});

it('keeps the page for an account with the permission, and refuses everybody else', function () {
    auth()->forgetGuards();
    $friend = User::factory()->withRole(Roles::USER)->create();
    $this->actingAs($friend)->get(route('media-shares.index'))->assertForbidden();
    $this->actingAs($friend)->post(route('media-shares.store'), postShare())->assertForbidden();
    $this->actingAs($friend)->put('/media-shares/1', ['name' => 'X'])->assertForbidden();
    $this->actingAs($friend)->delete('/media-shares/1')->assertForbidden();
    expect(MediaShare::query()->count())->toBe(0);

    auth()->forgetGuards();
    $this->flushSession();
    $this->get(route('media-shares.index'))->assertRedirect(route('login'));
});

it('creates a central share and writes an audit entry', function () {
    $root = mediaShareRoot();

    $this->post(route('media-shares.store'), postShare(['root_path' => $root.'/']))->assertRedirect(route('media-shares.index'))->assertSessionHasNoErrors();

    $share = MediaShare::query()->sole();
    expect($share->name)->toBe('Series')
        ->and($share->root_path)->toBe($root)
        ->and($share->path_mappings)->toBeNull();
    $entry = AuditEntry::query()->where('action', AuditAction::MediaShareCreated->value)->sole();
    expect($entry->subject_type)->toBe('media_share')
        ->and($entry->subject_id)->toBe($share->id)
        ->and($entry->context)->toEqual(['share' => 'Series', 'site' => 'central'])
        ->and($entry->outcome)->toBe(AuditOutcome::Done)
        ->and(json_encode($entry->context))->not->toContain($root);
});

it('accepts a root that is a symlink to a folder and stores the folder it points to', function () {
    $root = mediaShareRoot();
    $link = dirname($root).'/link-'.bin2hex(random_bytes(3));
    symlink($root, $link);

    $this->post(route('media-shares.store'), postShare(['root_path' => $link]))->assertSessionHasNoErrors();

    // The resolved folder, not the link: retargeting the link later must not move the share.
    expect(MediaShare::query()->sole()->root_path)->toBe($root)->not->toBe($link);
});

it('refuses a root that cannot be read, and does not say what the file system answered', function (string $root) {
    $this->post(route('media-shares.store'), postShare(['root_path' => $root]))
        ->assertSessionHasErrors(['root_path' => __('media_shares.root.unreadable')]);

    $error = session('errors')->first('root_path');
    expect($error)->not->toContain($root)->not->toContain('realpath')->not->toContain('Permission')
        ->and(MediaShare::query()->count())->toBe(0);
})->with([
    'a folder that does not exist' => ['/srv/tesserarr-test-missing'],
    'a file' => [fn () => tap(mediaShareRoot().'/file', fn (string $f) => file_put_contents($f, 'x'))],
]);

it('refuses a root that is no clean absolute path', function (string $root) {
    $this->post(route('media-shares.store'), postShare(['root_path' => $root]))
        ->assertSessionHasErrors(['root_path' => __('media_shares.root.format')]);

    expect(MediaShare::query()->count())->toBe(0);
})->with([
    'relative' => ['media/tv'],
    'a climb' => ['/srv/../etc'],
    'a dot' => ['/srv/./tv'],
    'a NUL byte' => ["/srv/\0tv"],
]);

it('refuses a name that is empty, too long, has control characters, or is taken (without regard to case)', function (string $name) {
    MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);

    $this->post(route('media-shares.store'), postShare(['name' => $name]))->assertSessionHasErrors('name');

    expect(MediaShare::query()->count())->toBe(1);
})->with([
    'empty' => [''],
    'too long' => [str_repeat('a', 81)],
    'a control character' => ["Bad\u{0007}name"],
    'taken' => ['Series'],
    'taken in other case' => ['SERIES'],
]);

it('says the name is taken in words', function () {
    MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);

    $this->post(route('media-shares.store'), postShare(['name' => 'series']))->assertSessionHasErrors(['name' => __('media_shares.name.taken')]);
});

it('offers only the central site type until satellites exist', function () {
    $this->post(route('media-shares.store'), postShare(['site_type' => 'satellite', 'satellite_id' => 1, 'root_name' => 'tv']))->assertSessionHasErrors('site_type');
    $this->post(route('media-shares.store'), postShare(['site_type' => 'cloud']))->assertSessionHasErrors('site_type');

    expect(MediaShare::query()->count())->toBe(0);
});

it('does not let a request set the path mappings, the satellite or a root name', function () {
    $this->post(route('media-shares.store'), postShare([
        'path_mappings' => [['from' => '/a', 'to' => '/b']],
        'satellite_id' => 4,
        'root_name' => 'tv',
    ]))->assertSessionHasNoErrors();

    $share = MediaShare::query()->sole();
    expect($share->path_mappings)->toBeNull()->and($share->satellite_id)->toBeNull()->and($share->root_name)->toBeNull();
});

it('renames a share and logs the old and the new name', function () {
    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);

    $this->put("/media-shares/{$share->id}", ['name' => 'TV shows'])->assertRedirect(route('media-shares.index'))->assertSessionHasNoErrors();

    expect($share->fresh()->name)->toBe('TV shows')
        ->and(AuditEntry::query()->where('action', AuditAction::MediaShareChanged->value)->sole()->context)->toEqual(['share' => 'TV shows', 'previous' => 'Series']);
});

it('keeps the root when a rename request names another one', function () {
    $root = mediaShareRoot();
    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => $root]);

    $this->put("/media-shares/{$share->id}", ['name' => 'Series', 'root_path' => mediaShareRoot(), 'path_mappings' => [['from' => '/a', 'to' => '/b']]])->assertSessionHasNoErrors();

    expect($share->fresh()->root_path)->toBe($root)->and($share->fresh()->path_mappings)->toBeNull();
});

it('lets a share keep its own name in a rename, and refuses another share\'s', function () {
    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    MediaShare::query()->create(['name' => 'Films', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);

    $this->put("/media-shares/{$share->id}", ['name' => 'SERIES'])->assertSessionHasNoErrors();
    $this->put("/media-shares/{$share->id}", ['name' => 'films'])->assertSessionHasErrors('name');

    expect($share->fresh()->name)->toBe('SERIES');
});

it('removes a share and logs it with its name', function () {
    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);

    $this->delete("/media-shares/{$share->id}")->assertRedirect(route('media-shares.index'));

    expect(MediaShare::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', AuditAction::MediaShareDeleted->value)->sole()->context)->toEqual(['share' => 'Series'])
        ->and(AuditEntry::query()->where('action', AuditAction::MediaShareDeleted->value)->sole()->subject_id)->toBe($share->id);
});

it('refuses to delete a share that still has grants', function () {
    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    $rule = grantOn($share, null, '');

    $this->delete("/media-shares/{$share->id}")->assertSessionHasErrors('share');
    expect(MediaShare::query()->count())->toBe(1)->and(AuditEntry::query()->where('action', AuditAction::MediaShareDeleted->value)->count())->toBe(0);

    $rule->delete();
    $this->delete("/media-shares/{$share->id}")->assertRedirect(route('media-shares.index'));
    expect(MediaShare::query()->count())->toBe(0);
});

it('answers 404 for a share that does not exist', function () {
    $this->put('/media-shares/999', ['name' => 'X'])->assertNotFound();
    $this->delete('/media-shares/999')->assertNotFound();
    $this->put('/media-shares/abc', ['name' => 'X'])->assertNotFound();
});

it('changes nothing when the audit entry cannot be written', function () {
    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    // The log cannot take an entry: the transaction around the change and the entry goes back with it.
    DB::statement('alter table audit_entries rename to audit_entries_gone');
    $this->withoutExceptionHandling();

    expect(fn () => $this->put("/media-shares/{$share->id}", ['name' => 'TV']))->toThrow(QueryException::class)
        ->and(fn () => $this->delete("/media-shares/{$share->id}"))->toThrow(QueryException::class)
        ->and(fn () => $this->post(route('media-shares.store'), postShare(['name' => 'Another'])))->toThrow(QueryException::class);

    expect($share->fresh()->name)->toBe('Series')->and(MediaShare::query()->count())->toBe(1);
});

it('keeps a name that looks like an address out of the audit log', function () {
    $this->post(route('media-shares.store'), postShare(['name' => 'ops@example.org']))->assertSessionHasNoErrors();

    expect(MediaShare::query()->sole()->name)->toBe('ops@example.org')
        ->and(AuditEntry::query()->where('action', AuditAction::MediaShareCreated->value)->sole()->context['share'])->toBe('[email]');
});

it('shows the share by its name in the audit log', function () {
    $share = MediaShare::query()->create(['name' => 'Series', 'site_type' => 'central', 'root_path' => mediaShareRoot()]);
    $this->put("/media-shares/{$share->id}", ['name' => 'TV']);

    $this->get('/audit?source=ui')->assertInertia(fn (Assert $page) => $page->where('entries.0.subject', 'TV'));
});
