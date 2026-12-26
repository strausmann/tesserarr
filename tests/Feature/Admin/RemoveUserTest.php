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
use App\Authorization\Permission;
use App\Authorization\PrivilegeEscalation;
use App\Authorization\Roles;
use App\Identity\Identity;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationService;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

/*
| Removing an account (issue #284, ADR-0025): what goes, what stays, and what
| the removal refuses. One test per kind of data of the table in the report of
| task 14 ("what happens to which data").
*/

/** The operator who removes: with the fresh confirmation the route asks for. */
function removing(User $actor): void
{
    test()->actingAs($actor)->withSession(confirmedFor($actor, SecurityAction::RemoveAccount));
}

/** @return array{0: User, 1: User} an operator and a user */
function operatorAndAnna(): array
{
    return [
        User::factory()->operator()->create(['username' => 'alex']),
        User::factory()->withRole(Roles::USER)->create(['username' => 'anna', 'display_name' => 'Anna Example']),
    ];
}

function remove(User $actor, User $target): TestResponse
{
    removing($actor);

    return test()->deleteJson("/users/{$target->id}");
}

it('deletes the account row and says so in the log, with the username', function () {
    [$alex, $anna] = operatorAndAnna();

    remove($alex, $anna)->assertOk();

    expect(User::query()->find($anna->id))->toBeNull();
    $entry = AuditEntry::query()->where('action', 'user.removed')->sole();
    expect($entry->subject_type)->toBe('user')
        ->and($entry->subject_id)->toBe($anna->id)
        ->and($entry->actor_id)->toBe($alex->id)
        ->and($entry->context['user'])->toBe('anna');
});

it('goes back to the list after a removal from the page', function () {
    [$alex, $anna] = operatorAndAnna();
    removing($alex);

    $this->from("/users/{$anna->id}")->delete("/users/{$anna->id}")->assertRedirect('/users');
});

it('ends the sessions of the removed account', function () {
    [$alex, $anna] = operatorAndAnna();
    DB::table('sessions')->insert(['id' => 'anna-session', 'user_id' => $anna->id, 'payload' => '', 'last_activity' => time()]);
    DB::table('sessions')->insert(['id' => 'alex-session', 'user_id' => $alex->id, 'payload' => '', 'last_activity' => time()]);

    remove($alex, $anna)->assertOk();

    expect(DB::table('sessions')->pluck('id')->all())->toBe(['alex-session']);
});

it('deletes the API tokens of the removed account and keeps their names in the log', function () {
    [$alex, $anna] = operatorAndAnna();
    $anna->createToken('Sonarr at Anna', ['catalog.browse']);
    $alex->createToken('mine', ['catalog.browse']);
    app(AuditLogger::class)->record(AuditAction::TokenIssued, Actor::user($anna), $anna->tokens()->sole(), ['label' => 'Sonarr at Anna']);

    remove($alex, $anna)->assertOk();

    expect(DB::table('personal_access_tokens')->pluck('name')->all())->toBe(['mine'])
        ->and(AuditEntry::query()->where('action', 'token.issue')->sole()->context['label'])->toBe('Sonarr at Anna');
});

it('deletes the role assignment', function () {
    [$alex, $anna] = operatorAndAnna();

    remove($alex, $anna)->assertOk();

    expect(DB::table('model_has_roles')->where('model_id', $anna->id)->count())->toBe(0)
        ->and(DB::table('model_has_roles')->where('model_id', $alex->id)->count())->toBe(1);
});

it('deletes the passkeys, identities, linking intents, recovery codes, address claims and confirmations', function () {
    [$alex, $anna] = operatorAndAnna();
    DB::table('passkeys')->insert([
        'user_id' => $anna->id, 'name' => 'Phone', 'credential_id' => 'cred-anna', 'credential' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    Identity::create(['user_id' => $anna->id, 'method' => 'plex', 'provider_key' => 'plex', 'subject' => '42']);
    DB::table('recovery_codes')->insert(['user_id' => $anna->id, 'factor' => 'totp', 'factor_ref' => 'x', 'code_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('link_intents')->insert([
        'user_id' => $anna->id, 'session_id_hash' => str_repeat('d', 64), 'target_method' => 'plex', 'token_hash' => str_repeat('b', 64),
        'expires_at' => now()->addHour(),
    ]);
    DB::table('account_email_claims')->insert(['bidx' => str_repeat('e', 64), 'user_id' => $anna->id, 'kind' => 'confirmed']);
    DB::table('email_confirmations')->insert(['user_id' => $anna->id, 'email_bidx' => str_repeat('e', 64), 'token_hash' => str_repeat('f', 64), 'expires_at' => now()->addHour()]);

    remove($alex, $anna)->assertOk();

    foreach (['passkeys', 'identities', 'recovery_codes', 'link_intents', 'account_email_claims', 'email_confirmations'] as $table) {
        expect(DB::table($table)->where('user_id', $anna->id)->count())->toBe(0, $table);
    }
});

it('deletes the individual grants and keeps the default grants and the grants the account created', function () {
    [$alex, $anna] = operatorAndAnna();
    $share = indexedShare(['Series/Alpha', 'Films/Gamma']);
    grantOn($share, $anna, 'Series');
    grantOn($share, null, 'Films');
    $byAnna = grantOn($share, $alex, 'Films');
    $byAnna->forceFill(['created_by' => $anna->id])->save();

    remove($alex, $anna)->assertOk();

    expect(DB::table('grants')->count())->toBe(2)
        ->and(DB::table('grants')->where('user_id', $anna->id)->count())->toBe(0)
        ->and(DB::table('grants')->where('id', $byAnna->id)->value('created_by'))->toBeNull();
});

it('keeps the log, names the removed account "anna (removed)" and resolves it in both languages', function () {
    [$alex, $anna] = operatorAndAnna();
    app(AuditLogger::class)->record(AuditAction::UserLocked, Actor::user($alex), $anna);
    app(AuditLogger::class)->record(AuditAction::PasswordChanged, Actor::user($anna), $anna);

    remove($alex, $anna)->assertOk();

    $rows = app(AuditPresenter::class)->present(AuditEntry::query()->orderBy('id')->get());
    expect($rows[0]['subject'])->toBe('anna (removed)')
        ->and($rows[1]['who'])->toBe('anna (removed)')
        ->and($rows[0]['who'])->toBe($alex->shownName());

    app()->setLocale('de');
    $rows = app(AuditPresenter::class)->present(AuditEntry::query()->orderBy('id')->get());
    expect($rows[1]['who'])->toBe('anna (entfernt)');
});

it('revokes the open invitations the account issued, logs each, and leaves the others alone', function () {
    [$alex] = operatorAndAnna();
    $second = User::factory()->operator()->create(['username' => 'jo']);
    $invitations = app(InvitationService::class);
    $open = $invitations->issue(Actor::user($second), note: 'for the neighbour')->invitation;
    $expired = $invitations->issue(Actor::user($second))->invitation;
    $expired->forceFill(['expires_at' => now()->subHour()])->save();
    $other = $invitations->issue(Actor::user($alex))->invitation;

    remove($alex, $second)->assertOk();

    expect($open->refresh()->revoked_at)->not->toBeNull()
        ->and($other->refresh()->revoked_at)->toBeNull()
        ->and($expired->refresh()->revoked_at)->toBeNull();
    $revoked = AuditEntry::query()->where('action', 'invitation.revoke')->sole();
    expect($revoked->context['invitation'])->toBe($open->id)->and($revoked->actor_id)->toBe($alex->id);
    expect(AuditEntry::query()->where('action', 'user.removed')->sole()->context['invitations_revoked'])->toBe(1);
});

it('deletes the recovery invitation of the account', function () {
    [$alex, $anna] = operatorAndAnna();
    app(InvitationService::class)->issue(Actor::user($alex), InvitationKind::Recovery, $anna);

    remove($alex, $anna)->assertOk();

    expect(Invitation::query()->where('kind', 'recovery')->count())->toBe(0);
});

it('empties note, address of origin and reservation of the invitation the account came from, and keeps the row', function () {
    [$alex, $anna] = operatorAndAnna();
    $issued = app(InvitationService::class)->issue(Actor::user($alex), note: 'Anna from next door');
    DB::table('invitations')->where('id', $issued->invitation->id)->update([
        'redeemed_at' => now(), 'redeemed_by_user_id' => $anna->id, 'redeemed_ip' => '192.0.2.7',
        'reserved_user_id' => $anna->id, 'reservation_hash' => str_repeat('c', 64), 'reserved_until' => now(),
    ]);

    remove($alex, $anna)->assertOk();

    $row = DB::table('invitations')->where('id', $issued->invitation->id)->first();
    expect($row)->not->toBeNull()
        ->and($row->note)->toBeNull()
        ->and($row->redeemed_ip)->toBeNull()
        ->and($row->redeemed_by_user_id)->toBeNull()
        ->and($row->reserved_user_id)->toBeNull()
        ->and($row->reservation_hash)->toBeNull()
        ->and($row->redeemed_at)->not->toBeNull();
});

it('refuses to remove the own account', function () {
    [$alex] = operatorAndAnna();
    User::factory()->operator()->create();

    remove($alex, $alex)->assertStatus(422)->assertJsonPath('error', 'cannot_remove_self');

    expect(User::query()->find($alex->id))->not->toBeNull();
});

it('refuses to remove the last active operator', function () {
    Role::create(['name' => 'deputy', 'guard_name' => 'web'])
        ->syncPermissions(Permission::values(Permission::assignableToUsers()));
    $deputy = User::factory()->withRole('deputy')->create();
    $operator = User::factory()->operator()->create();

    remove($deputy, $operator)->assertStatus(409)->assertJsonPath('error', 'last_operator');

    expect(User::query()->find($operator->id))->not->toBeNull()
        ->and(AuditEntry::query()->where('action', 'user.removed')->sole()->outcome->value)->toBe('denied');
});

it('asks the actor again inside the removal: a right lost since the request counts', function (Closure $lose) {
    Role::create(['name' => 'people', 'guard_name' => 'web'])->syncPermissions(['users.view', 'users.manage']);
    Role::create(['name' => 'looker', 'guard_name' => 'web'])->syncPermissions(['users.view']);
    $actor = User::factory()->withRole('people')->create();
    $target = User::factory()->withRole('looker')->create();
    $asAuthorised = User::query()->findOrFail($actor->id);

    $lose($actor);

    expect(fn () => app(AccountRemoval::class)->remove($target, $asAuthorised))->toThrow(PrivilegeEscalation::class)
        ->and(User::query()->find($target->id))->not->toBeNull();
})->with([
    'the actor was locked' => [fn (User $actor) => DB::table('users')->where('id', $actor->id)->update(['locked_at' => now()])],
    'the role lost users.manage' => [fn () => Role::findByName('people', 'web')->revokePermissionTo('users.manage')],
]);

it('refuses to remove an account with more permissions than the actor, and logs the refusal', function () {
    Role::create(['name' => 'people', 'guard_name' => 'web'])->syncPermissions(['users.view', 'users.manage']);
    $actor = User::factory()->withRole('people')->create();
    $operator = User::factory()->operator()->create();
    User::factory()->operator()->create();

    remove($actor, $operator)->assertStatus(403)->assertJsonPath('error', 'privilege_escalation');

    expect(User::query()->find($operator->id))->not->toBeNull()
        ->and(AuditEntry::query()->where('action', 'user.removed')->sole()->outcome->value)->toBe('denied');
});

it('refuses a removal without users.manage', function () {
    Role::create(['name' => 'looker', 'guard_name' => 'web'])->syncPermissions(['users.view']);
    $actor = User::factory()->withRole('looker')->create();
    [, $anna] = operatorAndAnna();

    remove($actor, $anna)->assertForbidden();

    expect(User::query()->find($anna->id))->not->toBeNull();
});

it('refuses a removal without a fresh confirmation', function () {
    [$alex, $anna] = operatorAndAnna();

    $this->actingAs($alex)->deleteJson("/users/{$anna->id}")
        ->assertStatus(403)
        ->assertJsonPath('error', 'confirmation_required')
        ->assertJsonPath('action', 'remove_account');

    expect(User::query()->find($anna->id))->not->toBeNull();
});

it('does not remove twice with one confirmation', function () {
    [$alex, $anna] = operatorAndAnna();
    $bob = User::factory()->withRole(Roles::USER)->create();
    removing($alex);

    $this->deleteJson("/users/{$anna->id}")->assertOk();
    $this->deleteJson("/users/{$bob->id}")->assertStatus(403)->assertJsonPath('error', 'confirmation_required');
});

it('closes the door of a removed account at once: its session is signed out and its token is refused', function () {
    [$alex, $anna] = operatorAndAnna();
    $plain = $anna->createToken('t', ['catalog.browse'])->plainTextToken;
    $this->actingAs($anna)->get('/shared')->assertOk();

    remove($alex, $anna)->assertOk();
    auth()->forgetGuards();

    $this->actingAs($anna)->get('/shared')->assertRedirect('/login');
    auth()->forgetGuards();
    $this->withToken($plain)->getJson('/api/v1/catalog/shares')->assertUnauthorized();
});
