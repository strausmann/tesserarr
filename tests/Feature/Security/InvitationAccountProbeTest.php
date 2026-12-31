<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
| Account ids are sequential. Who may issue invitations but not see the
| accounts must not learn from the answer whether an id is taken: an unknown
| account and one the actor may not recover answer alike.
*/

beforeEach(function () {
    $this->withHeader('X-Requested-With', 'tesserarr');
    $this->other = User::factory()->create();
    $this->unknown = (int) User::query()->max('id') + 1000;
});

it('answers an unknown account and one the actor may not recover alike', function (array $extra) {
    $actor = accountWithCustomRole(Permission::InvitationsCreate);
    $ask = fn (int $id) => $this->actingAs($actor)->postJson('/api/v1/app/invitations', ['user' => $id, ...$extra]);

    $existing = $ask($this->other->id);
    $unknown = $ask($this->unknown);

    expect($existing->status())->toBe($unknown->status())->toBe(422)
        ->and($existing->json())->toBe($unknown->json());
})->with([
    'a plain request' => [[]],
    'a request with a bad field besides' => [['days' => 'many']],
]);

it('logs the refused attempt on an account that exists', function () {
    $actor = accountWithCustomRole(Permission::InvitationsCreate);

    $this->actingAs($actor)->postJson('/api/v1/app/invitations', ['user' => $this->other->id])->assertStatus(422);

    $entry = AuditEntry::query()->where('action', AuditAction::InvitationIssued->value)->sole();
    expect($entry->outcome)->toBe(AuditOutcome::Denied);
});

it('takes the same queries for an unknown account as for one the actor may not recover', function (array $permissions) {
    $actor = accountWithCustomRole(...$permissions);
    $operator = User::factory()->operator()->create();
    $queries = function (int $id) use ($actor): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($actor)->postJson('/api/v1/app/invitations', ['user' => $id])->assertStatus(422);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries($this->unknown);

    expect($queries($operator->id))->toBe($queries($this->unknown));
})->with([
    'who may only invite' => [[Permission::InvitationsCreate]],
    'who may also manage accounts' => [[Permission::InvitationsCreate, Permission::UsersManage]],
]);

it('keeps the recovery of an account for who may recover it without seeing the list', function () {
    $actor = accountWithCustomRole(Permission::InvitationsCreate, Permission::UsersManage, Permission::CatalogBrowse);
    $this->other->syncRoles([]);

    // Past the question which account it is: the next thing asked for is the fresh second factor.
    $response = $this->actingAs($actor)->postJson('/api/v1/app/invitations', ['user' => $this->other->id]);

    expect($response->status())->not->toBe(422)->not->toBe(201);
});

it('still names an unknown account to who sees the accounts', function () {
    $actor = accountWithCustomRole(Permission::InvitationsCreate, Permission::UsersView);

    $this->actingAs($actor)->postJson('/api/v1/app/invitations', ['user' => $this->unknown])
        ->assertStatus(422)->assertJsonValidationErrors('user');
});
