<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Catalog\Grant;
use App\Indexing\FolderIndexEntry;
use App\Indexing\IndexWriter;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
| Rules of folders that the index lost (task 21, security review L4): a new
| folder of the same name must not inherit them, a short disappearance must not
| delete them. A scan marks them orphaned (inactive, kept); an operator
| reactivates or deletes them.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->friend = catalogFriend();
    $this->share = indexedShare(['Neu', 'Serien/Alpha', 'Filme']);
});

/** A full scan that reports exactly $folders (and the root) and so loses every other folder. */
function scanReporting(MediaShare $share, array $folders): void
{
    $all = [''];
    foreach ($folders as $folder) {
        $path = '';
        foreach (explode('/', $folder) as $segment) {
            $path = $path === '' ? $segment : $path.'/'.$segment;
            $all[] = $path;
        }
    }
    $entries = array_map(fn (string $path) => new FolderIndexEntry($path, 0, 0, 1000, 1_700_000_000), array_values(array_unique($all)));

    app(IndexWriter::class)->apply($share, $entries, '', true, now()->addSeconds(30));
}

function reactivate(User $by, Grant $rule)
{
    return test()->actingAs($by)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/grants/'.$rule->id.'/reactivate');
}

it('marks the rule of a folder the index lost as orphaned and keeps it', function () {
    $own = grantOn($this->share, $this->friend, 'Neu');
    $kept = grantOn($this->share, $this->friend, 'Filme');
    $whole = grantOn($this->share, null, '');

    scanReporting($this->share, ['Serien/Alpha', 'Filme']);

    expect($own->fresh()->orphaned_at)->not->toBeNull()
        ->and($kept->fresh()->orphaned_at)->toBeNull()
        // The whole share is no folder the index can lose.
        ->and($whole->fresh()->orphaned_at)->toBeNull()
        ->and(Grant::query()->count())->toBe(3);
});

it('does not let a new folder of the same name inherit the rule', function () {
    $this->friend2 = catalogFriend();
    grantOn($this->share, $this->friend, 'Neu');
    expect(levelNames(getLevel($this->friend, $this->share)))->toBe(['Neu']);

    scanReporting($this->share, ['Serien/Alpha', 'Filme']);
    // Weeks later somebody creates a folder of that name, with other content.
    scanReporting($this->share, ['Neu/Privat', 'Serien/Alpha', 'Filme']);

    getLevel($this->friend, $this->share, ['path' => 'Neu'])->assertForbidden();
    // The share itself shows him nothing either.
    getLevel($this->friend, $this->share)->assertForbidden();
});

it('does not delete the rule of a folder that is gone for one scan', function () {
    $rule = grantOn($this->share, $this->friend, 'Neu');

    scanReporting($this->share, ['Serien/Alpha', 'Filme']);
    scanReporting($this->share, ['Neu', 'Serien/Alpha', 'Filme']);

    // Back in the index, but nobody has said it is the same folder: the rule stays shut, and stays there.
    expect(Grant::query()->whereKey($rule->id)->exists())->toBeTrue()
        ->and($rule->fresh()->orphaned_at)->not->toBeNull();
    getLevel($this->friend, $this->share, ['path' => 'Neu'])->assertForbidden();
});

it('lets an operator reactivate the rule once the folder is known again', function () {
    $rule = grantOn($this->share, $this->friend, 'Neu');
    scanReporting($this->share, ['Serien/Alpha', 'Filme']);

    // The index does not know the folder: nothing to reactivate it on.
    reactivate($this->operator, $rule)->assertStatus(422)->assertJsonPath('error', 'unknown_path');
    expect($rule->fresh()->orphaned_at)->not->toBeNull();

    scanReporting($this->share, ['Neu', 'Serien/Alpha', 'Filme']);
    reactivate($this->operator, $rule)->assertOk()->assertJsonPath('reactivated', true);

    expect($rule->fresh()->orphaned_at)->toBeNull()
        ->and(levelNames(getLevel($this->friend, $this->share)))->toBe(['Neu'])
        ->and(AuditEntry::query()->where('action', 'grant.reactivate')->sole()->context['path'])->toBe('Neu');
});

it('locks the folder row while it reactivates, so that a scan cannot remove the folder in between', function () {
    $rule = grantOn($this->share, $this->friend, 'Neu');
    scanReporting($this->share, ['Serien/Alpha', 'Filme']);
    scanReporting($this->share, ['Neu', 'Serien/Alpha', 'Filme']);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });
    reactivate($this->operator, $rule)->assertOk();

    $locking = array_filter($queries, fn (string $sql) => str_contains($sql, 'from "folder_index"') && str_contains($sql, 'for update'));
    expect($locking)->not->toBeEmpty();
});

it('locks the folder rows while a bulk grant writes rules, so that a scan cannot remove a folder in between', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    test()->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')
        ->postJson('/api/v1/app/shares/'.$this->share->id.'/grants/bulk', ['paths' => ['Neu', 'Filme'], 'action' => 'grant', 'audience' => 'all'])->assertOk();

    expect(array_filter($queries, fn (string $sql) => str_contains($sql, 'from "folder_index"') && str_contains($sql, 'for update')))->not->toBeEmpty();
});

it('marks the rule of a locked account in the list, because it does nothing', function () {
    $locked = User::factory()->withRole('user')->create(['locked_at' => now()]);
    grantOn($this->share, $locked, 'Filme');
    grantOn($this->share, $this->friend, 'Serien');
    grantOn($this->share, null, 'Neu');

    $rules = test()->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/shares/'.$this->share->id.'/grants')->assertOk()->json('rules');

    expect(collect($rules)->mapWithKeys(fn ($r) => [$r['path'] => $r['user_locked']])->all())->toBe(['Filme' => true, 'Neu' => false, 'Serien' => false]);
});

it('lets only grants.manage reactivate a rule', function () {
    $rule = grantOn($this->share, $this->friend, 'Neu');
    scanReporting($this->share, ['Neu', 'Filme']);
    Grant::query()->whereKey($rule->id)->update(['orphaned_at' => now()]);

    reactivate($this->friend, $rule)->assertForbidden();
    reactivate(userWithPermissions(['catalog.browse']), $rule)->assertForbidden();
    expect($rule->fresh()->orphaned_at)->not->toBeNull();
});

it('says nothing to reactivate for a rule that is not orphaned', function () {
    $rule = grantOn($this->share, $this->friend, 'Filme');

    reactivate($this->operator, $rule)->assertStatus(422)->assertJsonPath('error', 'not_orphaned');
});

it('shows the rule as orphaned in the list and leaves it out of the states of the folders', function () {
    grantOn($this->share, $this->friend, 'Neu');
    grantOn($this->share, $this->friend, 'Filme');
    scanReporting($this->share, ['Neu', 'Filme']);
    Grant::query()->where('relative_path', 'Neu')->update(['orphaned_at' => now()]);

    $rules = test()->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/shares/'.$this->share->id.'/grants')->assertOk()->json('rules');
    expect(collect($rules)->mapWithKeys(fn ($r) => [$r['path'] => $r['orphaned']])->all())->toBe(['Filme' => false, 'Neu' => true]);

    $level = getLevel($this->operator, $this->share);
    $state = collect($level->json('entries'))->mapWithKeys(fn ($e) => [$e['name'] => $e['rule']['state'] ?? null])->all();
    expect($state['Neu'])->toBe('none')->and($state['Filme'])->toBe('users');
});

it('gives the share to nobody through an orphaned rule', function () {
    $other = indexedShare(['X'], 'Other');
    grantOn($other, $this->friend, 'X');
    scanReporting($other, []);

    // The only rule on the share is orphaned: the share is not even listed.
    $shares = test()->withToken($this->friend->createToken('t', ['catalog.browse'])->plainTextToken)->getJson('/api/v1/catalog/shares')->assertOk();
    expect(collect($shares->json())->flatten(1)->pluck('name')->all())->not->toContain('Other');
});

it('writes the rule again, active, when the operator grants an orphaned path', function () {
    $rule = grantOn($this->share, $this->friend, 'Neu');
    scanReporting($this->share, ['Serien/Alpha', 'Filme']);
    scanReporting($this->share, ['Neu', 'Serien/Alpha', 'Filme']);

    test()->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')
        ->postJson('/api/v1/app/shares/'.$this->share->id.'/grants/bulk', ['paths' => ['Neu'], 'action' => 'grant', 'audience' => 'user', 'user_id' => $this->friend->id])
        ->assertOk()->assertJson(['changed' => 1]);

    expect($rule->fresh()->orphaned_at)->toBeNull()->and(Grant::query()->count())->toBe(1);
});

it('marks the rules of a subtree that a rescan of the folder loses', function () {
    $deep = grantOn($this->share, $this->friend, 'Serien/Alpha');
    $other = grantOn($this->share, $this->friend, 'Filme');

    app(IndexWriter::class)->apply($this->share, [new FolderIndexEntry('Serien', 0, 0, 1000, 1_700_000_000)], 'Serien', true, now()->addSeconds(30));

    expect($deep->fresh()->orphaned_at)->not->toBeNull()->and($other->fresh()->orphaned_at)->toBeNull();
});

it('lists an orphaned rule as such in tesserarr:grant:list', function () {
    grantOn($this->share, $this->friend, 'Neu');
    scanReporting($this->share, ['Filme']);

    $this->artisan('tesserarr:grant:list')->expectsOutputToContain('orphaned')->assertSuccessful();
});
