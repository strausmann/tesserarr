<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\AccountRemoval;
use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditPresenter;
use App\Catalog\BulkGrantAction;
use App\Catalog\Grant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The rules of a share for the people who keep them (task 21): the bulk
| action (all or nothing, up to 500 folders), the list and the removal of
| one rule, all behind grants.manage and written to the audit log.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->friend = catalogFriend();
    $this->share = indexedShare(['Serien/Alpha', 'Serien/Beta', 'Filme/Gamma']);
});

function bulk(User $by, $share, array $body)
{
    return test()->actingAs($by)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/shares/'.$share->id.'/grants/bulk', $body);
}

it('grants many folders to one account in one step and says what changed', function () {
    bulk($this->operator, $this->share, ['paths' => ['Serien/Alpha', 'Filme'], 'action' => 'grant', 'audience' => 'user', 'user_id' => $this->friend->id])
        ->assertOk()->assertJson(['changed' => 2, 'unchanged' => 0]);

    expect(Grant::query()->where('user_id', $this->friend->id)->orderBy('relative_path')->pluck('relative_path')->all())->toBe(['Filme', 'Serien/Alpha']);

    // Twice is no error: the rule is there once.
    bulk($this->operator, $this->share, ['paths' => ['Serien/Alpha', 'Serien/Beta'], 'action' => 'grant', 'audience' => 'user', 'user_id' => $this->friend->id])
        ->assertOk()->assertJson(['changed' => 1, 'unchanged' => 1]);
    expect(Grant::query()->count())->toBe(3);
});

it('grants the default grant and revokes both kinds', function () {
    bulk($this->operator, $this->share, ['paths' => ['Serien'], 'action' => 'grant', 'audience' => 'all'])->assertOk()->assertJson(['changed' => 1]);
    grantOn($this->share, $this->friend, 'Serien');

    bulk($this->operator, $this->share, ['paths' => ['Serien'], 'action' => 'revoke', 'audience' => 'user', 'user_id' => $this->friend->id])->assertOk()->assertJson(['changed' => 1]);
    expect(Grant::query()->whereNull('user_id')->count())->toBe(1);

    bulk($this->operator, $this->share, ['paths' => ['Serien', 'Filme'], 'action' => 'revoke', 'audience' => 'all'])->assertOk()->assertJson(['changed' => 1, 'unchanged' => 1]);
    expect(Grant::query()->count())->toBe(0);
});

it('refuses the whole action for one unknown or unclean path and writes nothing', function () {
    foreach (['Serien/Gibtsnicht', 'Serien/../Filme', '/Serien', 'Serien/'] as $bad) {
        bulk($this->operator, $this->share, ['paths' => ['Serien/Alpha', $bad], 'action' => 'grant', 'audience' => 'all'])
            ->assertStatus(422)->assertJsonPath('error', str_contains($bad, 'Gibts') ? 'unknown_path' : 'invalid_path');
    }

    expect(Grant::query()->count())->toBe(0)->and(AuditEntry::query()->where('action', 'grant.create')->count())->toBe(0);
});

it('refuses no path, too many paths and an account that does not exist', function () {
    // Counted before the rules are built: a list of a hundred thousand entries costs nothing per entry.
    bulk($this->operator, $this->share, ['paths' => range(1, 100_000), 'action' => 'grant', 'audience' => 'all'])->assertStatus(422)->assertJsonPath('error', 'too_many_paths');
    bulk($this->operator, $this->share, ['paths' => [], 'action' => 'grant', 'audience' => 'all'])->assertStatus(422);
    bulk($this->operator, $this->share, ['paths' => array_map(fn ($i) => 'Serien/F'.$i, range(1, BulkGrantAction::MAX_PATHS + 1)), 'action' => 'grant', 'audience' => 'all'])
        ->assertStatus(422)->assertJsonPath('error', 'too_many_paths');
    bulk($this->operator, $this->share, ['paths' => ['Serien'], 'action' => 'grant', 'audience' => 'user', 'user_id' => 999999])
        ->assertStatus(422)->assertJsonPath('error', 'unknown_user');
    expect(Grant::query()->count())->toBe(0);
});

it('takes the maximum of 500 folders with long paths through the raised body limit', function () {
    $paths = array_map(fn ($i) => $i.'/'.implode('/', array_fill(0, 62, 'abcdefghijklmnopqrstuvwxyz01234')), range(1, BulkGrantAction::MAX_PATHS));
    // Not in the index: it is refused for that, not for its size (a 413 would be the limit).
    bulk($this->operator, $this->share, ['paths' => $paths, 'action' => 'revoke', 'audience' => 'all'])->assertOk()->assertJson(['changed' => 0, 'unchanged' => 500]);
});

it('writes one audit entry per folder that was changed, with its path', function () {
    bulk($this->operator, $this->share, ['paths' => ['Serien/Alpha', 'Serien/Beta'], 'action' => 'grant', 'audience' => 'all'])->assertOk();
    bulk($this->operator, $this->share, ['paths' => ['Filme'], 'action' => 'grant', 'audience' => 'user', 'user_id' => $this->friend->id])->assertOk();

    $entries = AuditEntry::query()->where('action', 'grant.create')->orderBy('id')->get();
    expect($entries)->toHaveCount(3)
        ->and($entries->map(fn ($e) => $e->context['path'])->all())->toBe(['Serien/Alpha', 'Serien/Beta', 'Filme'])
        ->and($entries[0]->context['audience'])->toBe('all')
        ->and($entries[2]->context['user'])->toBe($this->friend->id);
});

it('names the friend of a rule by the name the account has now, and marks a removed one', function () {
    bulk($this->operator, $this->share, ['paths' => ['Filme'], 'action' => 'grant', 'audience' => 'user', 'user_id' => $this->friend->id])->assertOk();
    bulk($this->operator, $this->share, ['paths' => ['Filme'], 'action' => 'revoke', 'audience' => 'user', 'user_id' => $this->friend->id])->assertOk();
    $this->friend->forceFill(['display_name' => 'Renamed Friend'])->save();
    $shown = fn () => array_map(fn (array $entry) => $entry['context']['user'], app(AuditPresenter::class)->present(
        AuditEntry::query()->whereIn('action', ['grant.create', 'grant.delete'])->orderBy('id')->get(),
    ));

    expect($shown())->toBe(['Renamed Friend', 'Renamed Friend']);

    // Nothing of the account is left but the entry of its removal, which keeps the username.
    app(AccountRemoval::class)->remove($this->friend->refresh(), $this->operator);
    expect($shown())->toBe(array_fill(0, 2, __('users.removed_name', ['name' => $this->friend->username])));
});

it('shows an entry of before, which holds a username, as it is', function () {
    app(AuditLogger::class)->record(AuditAction::GrantCreated, Actor::user($this->operator), $this->share, ['share' => $this->share->name, 'user' => 'alice']);

    expect(app(AuditPresenter::class)->present(AuditEntry::query()->where('action', 'grant.create')->get())[0]['context']['user'])->toBe('alice');
});

it('writes an audit entry for every one of 120 folders granted and revoked, and only for the ones that really changed', function () {
    $folders = array_map(fn ($i) => 'Serien/F'.$i, range(1, 120));
    indexFolders($this->share, $folders);

    bulk($this->operator, $this->share, ['paths' => $folders, 'action' => 'grant', 'audience' => 'all'])->assertOk()->assertJson(['changed' => 120]);
    expect(AuditEntry::query()->where('action', 'grant.create')->count())->toBe(120);

    // Asked again: nothing changed, nothing is written.
    bulk($this->operator, $this->share, ['paths' => $folders, 'action' => 'grant', 'audience' => 'all'])->assertOk()->assertJson(['changed' => 0]);
    expect(AuditEntry::query()->where('action', 'grant.create')->count())->toBe(120);

    // Revoke 120 plus one that never had a rule: the entries name the 120 that were removed, not the ones asked for.
    bulk($this->operator, $this->share, ['paths' => [...$folders, 'Filme'], 'action' => 'revoke', 'audience' => 'all'])->assertOk()->assertJson(['changed' => 120, 'unchanged' => 1]);
    $deleted = AuditEntry::query()->where('action', 'grant.delete')->get()->map(fn ($e) => $e->context['path'])->all();
    expect($deleted)->toHaveCount(120)->and($deleted)->not->toContain('Filme');
});

it('rolls the rules back when an audit entry cannot be written (the change and its entries are one transaction)', function () {
    DB::unprepared("create function t_refuse_audit() returns trigger language plpgsql as \$\$ begin if new.context->>'path' = 'Serien/Beta' then raise exception 'audit refused'; end if; return new; end \$\$");
    DB::unprepared('create trigger t_refuse_audit before insert on audit_entries for each row execute function t_refuse_audit()');

    $this->withoutExceptionHandling();
    expect(fn () => bulk($this->operator, $this->share, ['paths' => ['Serien/Alpha', 'Serien/Beta'], 'action' => 'grant', 'audience' => 'all']))->toThrow(QueryException::class);

    expect(Grant::query()->count())->toBe(0)->and(AuditEntry::query()->where('action', 'grant.create')->count())->toBe(0);
});

it('rolls the removal of a rule back when its audit entry cannot be written', function () {
    $rule = grantOn($this->share, null, 'Serien/Beta');
    DB::unprepared("create function t_refuse_audit() returns trigger language plpgsql as \$\$ begin if new.action = 'grant.delete' then raise exception 'audit refused'; end if; return new; end \$\$");
    DB::unprepared('create trigger t_refuse_audit before insert on audit_entries for each row execute function t_refuse_audit()');

    $this->withoutExceptionHandling();
    expect(fn () => test()->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')->deleteJson('/api/v1/app/grants/'.$rule->id))->toThrow(QueryException::class);

    expect(Grant::query()->whereKey($rule->id)->exists())->toBeTrue();
});

it('tells a revoke that the folder stays visible, and through which rule', function () {
    grantOn($this->share, null, 'Serien');
    grantOn($this->share, $this->friend, 'Serien/Alpha');

    $answer = bulk($this->operator, $this->share, ['paths' => ['Serien/Alpha'], 'action' => 'revoke', 'audience' => 'user', 'user_id' => $this->friend->id])->assertOk();

    expect($answer->json('changed'))->toBe(1)
        ->and($answer->json('still_visible'))->toBe([['path' => 'Serien/Alpha', 'via_path' => 'Serien', 'via_audience' => 'all']]);
    // The friend still opens it: that is what the warning is about.
    expect(levelNames(getLevel($this->friend, $this->share, ['path' => 'Serien'])))->toContain('Alpha');
});

it('names a rule on a parent folder of the same account as the reason', function () {
    grantOn($this->share, $this->friend, 'Serien');
    grantOn($this->share, $this->friend, 'Serien/Alpha');

    $answer = bulk($this->operator, $this->share, ['paths' => ['Serien/Alpha'], 'action' => 'revoke', 'audience' => 'user', 'user_id' => $this->friend->id])->assertOk();

    expect($answer->json('still_visible.0.via_path'))->toBe('Serien')->and($answer->json('still_visible.0.via_audience'))->toBe('user');
});

it('does not warn when nothing covers the folder any more, and lists paths without a rule', function () {
    grantOn($this->share, $this->friend, 'Serien/Alpha');

    $answer = bulk($this->operator, $this->share, ['paths' => ['Serien/Alpha', 'serien/alpha'], 'action' => 'revoke', 'audience' => 'user', 'user_id' => $this->friend->id])->assertOk();

    expect($answer->json('still_visible'))->toBe([])->and($answer->json('no_rule'))->toBe(['serien/alpha']);
});

it('does not count the rule of another account as a reason for "everybody"', function () {
    $other = catalogFriend();
    grantOn($this->share, null, 'Serien/Alpha');
    grantOn($this->share, $other, 'Serien');

    $answer = bulk($this->operator, $this->share, ['paths' => ['Serien/Alpha'], 'action' => 'revoke', 'audience' => 'all'])->assertOk();

    expect($answer->json('still_visible'))->toBe([]);
});

it('warns about the remaining rule when a single rule is removed', function () {
    grantOn($this->share, null, 'Serien');
    $own = grantOn($this->share, $this->friend, 'Serien/Alpha');

    $answer = test()->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')->deleteJson('/api/v1/app/grants/'.$own->id)->assertOk();

    expect($answer->json('removed'))->toBeTrue()
        ->and($answer->json('still_visible'))->toBe([['path' => 'Serien/Alpha', 'via_path' => 'Serien', 'via_audience' => 'all']]);
});

it('lets only grants.manage use the rule routes', function () {
    $rule = grantOn($this->share, null, 'Serien');
    $reader = userWithPermissions(['catalog.browse']);

    foreach ([$this->friend, $reader] as $who) {
        bulk($who, $this->share, ['paths' => ['Serien'], 'action' => 'grant', 'audience' => 'all'])->assertForbidden();
        test()->actingAs($who)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/shares/'.$this->share->id.'/grants')->assertForbidden();
        test()->actingAs($who)->withHeader('X-Requested-With', 'tesserarr')->deleteJson('/api/v1/app/grants/'.$rule->id)->assertForbidden();
    }
    expect(Grant::query()->count())->toBe(1);
});

it('lists the rules by path with a keyset cursor and removes one rule', function () {
    foreach (['Serien/Alpha', 'Serien/Beta', 'Filme'] as $path) {
        grantOn($this->share, $this->friend, $path);
    }
    grantOn($this->share, null, 'Filme');

    $first = test()->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/shares/'.$this->share->id.'/grants')->assertOk();
    expect($first->json('total'))->toBe(4)->and(array_column($first->json('rules'), 'path'))->toBe(['Filme', 'Filme', 'Serien/Alpha', 'Serien/Beta']);

    $id = $first->json('rules.0.id');
    test()->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')->deleteJson('/api/v1/app/grants/'.$id)->assertOk();
    expect(Grant::query()->count())->toBe(3)->and(AuditEntry::query()->where('action', 'grant.delete')->count())->toBe(1);
});

it('shows the rules page to grants.manage only, with the share and the accounts by username', function () {
    $url = '/media-shares/'.$this->share->id.'/grants';

    test()->actingAs($this->friend)->get($url)->assertForbidden();
    test()->actingAs($this->operator)->get('/media-shares/999999/grants')->assertNotFound();

    $locked = User::factory()->create(['username' => 'locked-one', 'locked_at' => now()]);
    test()->actingAs($this->operator)->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->component('admin/Grants')
        ->where('share.name', 'Series')
        ->where('users_truncated', false)
        ->has('users', fn ($users) => $users->each(fn ($user) => $user->hasAll(['id', 'username'])->etc()))
        ->whereNot('users.0.username', $locked->username));
});

it('keeps folder names with leading or trailing blanks as they are on disk', function () {
    $share = indexedShare([' Padded ', ' Padded /Inner', '   '], 'Blanks');

    bulk($this->operator, $share, ['paths' => [' Padded ', '   '], 'action' => 'grant', 'audience' => 'user', 'user_id' => $this->friend->id])
        ->assertOk()->assertJson(['changed' => 2]);

    expect(Grant::query()->where('media_share_id', $share->id)->orderBy('relative_path')->pluck('relative_path')->all())->toBe(['   ', ' Padded ']);
    // The level of such a folder is asked for by its real name, too.
    $level = test()->actingAs($this->friend)->withHeader('X-Requested-With', 'tesserarr')->getJson('/api/v1/app/catalog/shares/'.$share->id.'/level?path='.rawurlencode(' Padded '))->assertOk();
    expect(levelNames($level))->toBe(['Inner']);
});

it('pages through more than 50 whole-share rules, the empty path included', function () {
    foreach (User::factory()->count(52)->create() as $user) {
        grantOn($this->share, $user, '');
    }
    $as = fn () => test()->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr');

    $first = $as()->getJson('/api/v1/app/shares/'.$this->share->id.'/grants')->assertOk();
    expect($first->json('rules'))->toHaveCount(50)->and($first->json('next'))->not->toBeNull();

    [$path, $id] = $first->json('next');
    $second = $as()->getJson('/api/v1/app/shares/'.$this->share->id.'/grants?after_path='.rawurlencode($path).'&after_id='.$id)->assertOk();
    $ids = array_merge(array_column($first->json('rules'), 'id'), array_column($second->json('rules'), 'id'));

    expect($second->json('rules'))->toHaveCount(2)->and(array_unique($ids))->toHaveCount(52);
});
