<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Catalog\Grant;
use App\Database\Restore\EndAccess;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Invitations\InvalidInvitationRequest;
use App\Invitations\Invitation;
use App\Invitations\InvitationKind;
use App\Invitations\InvitationNotRedeemable;
use App\Invitations\InvitationService;
use App\Invitations\SetupCode;
use App\Mail\ConfirmEmailMail;
use App\Mail\EmailChangeRequestedMail;
use App\Mail\RecoveryInvitationMail;
use App\Mail\RecoveryLinkIssuedMail;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\MfaPolicy;
use App\Mfa\SecurityAction;
use App\Mfa\SignInEpoch;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailConfirmation;
use App\Privacy\EmailKeyRequired;
use App\Privacy\EmailReservationBlocked;
use App\Privacy\InvalidConfirmationLink;
use App\Privacy\PiiKeys;
use App\Settings\Settings;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Spatie\Permission\Models\Role;
use Tests\Support\Mail\TestKeys;
use Tests\Support\Mail\WithheldNotice;
use Tests\TestCase;

/*
| What ends when an account is contained (ADR-0030): a lock, a recovery, a
| new password and a demotion take sessions and open links with them; a way
| into another account asks for a fresh second factor.
*/

beforeEach(function () {
    $this->realMail = Mail::getFacadeRoot();
    Mail::fake();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    $this->operator = User::factory()->create(['username' => 'op']);
    $this->operator->assignRole(Roles::OPERATOR);
});

/** A request of the interface to its own API, as $user. */
function ui(User $user): TestCase
{
    return test()->actingAs($user)->withHeader('X-Requested-With', 'tesserarr');
}

function links(): InvitationService
{
    return app(InvitationService::class);
}

function recoveryFor(User $target, ?User $by = null): Invitation
{
    return links()->issue($by === null ? Actor::cli('test') : Actor::user($by), InvitationKind::Recovery, $target)->invitation;
}

function accessBy(User $issuer): Invitation
{
    return links()->issue(Actor::user($issuer))->invitation;
}

function oidcClaim(string $subject): IdentityClaim
{
    return new IdentityClaim(LoginMethod::Oidc, 'example', $subject, 'name-'.$subject);
}

function revoked(Invitation $invitation): bool
{
    return $invitation->refresh()->revoked_at !== null;
}

/** An account with an own role that has exactly $permissions. */
function staff(Permission ...$permissions): User
{
    return accountWithCustomRole(...$permissions);
}

/** An account that may issue access invitations. */
function inviter(): User
{
    return staff(Permission::InvitationsCreate, Permission::CatalogBrowse, Permission::TokensManageOwn);
}

/* --- G-1: a recovery link is a way into another account --- */

it('asks for a fresh factor before a recovery link is made, and none for an access invitation', function () {
    $target = User::factory()->create();

    ui($this->operator)->postJson('/api/v1/app/invitations', ['user' => $target->id])
        ->assertForbidden()->assertJson(['error' => 'confirmation_required', 'action' => 'recovery_link']);
    expect(Invitation::query()->count())->toBe(0);

    ui($this->operator)->postJson('/api/v1/app/invitations', [])->assertCreated();
    ui($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::RecoveryLink))
        ->postJson('/api/v1/app/invitations', ['user' => $target->id])->assertCreated();
});

it('asks for a fresh factor before a factor is reset', function () {
    $target = User::factory()->create();
    withConfirmedTotp($target);

    ui($this->operator)->postJson("/api/v1/app/users/{$target->id}/factors/reset", ['factor' => 'totp'])
        ->assertForbidden()->assertJson(['action' => 'reset_factors']);
    expect($target->refresh()->two_factor_secret)->not->toBeNull();

    ui($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ResetFactors))
        ->postJson("/api/v1/app/users/{$target->id}/factors/reset", ['factor' => 'totp'])->assertSuccessful();
});

it('makes no recovery link for the own account, also with a proof', function () {
    ui($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::RecoveryLink))
        ->postJson('/api/v1/app/invitations', ['user' => $this->operator->id])
        ->assertUnprocessable()->assertJsonValidationErrors('user');
    expect(Invitation::query()->count())->toBe(0);
});

it('makes no recovery link through an API access', function () {
    $target = User::factory()->create();
    $token = $this->operator->createToken('script', ['invitations.create', 'users.manage'])->accessToken;

    expect(fn () => links()->issue(Actor::token($token, $this->operator), InvitationKind::Recovery, $target))
        ->toThrow(InvalidInvitationRequest::class)
        ->and(Invitation::query()->count())->toBe(0);
});

it('tells the owner of a confirmed address about every recovery link, without the link', function () {
    $target = User::factory()->withConfirmedEmail('sam@example.org')->create();

    $issued = links()->issue(Actor::cli('test'), InvitationKind::Recovery, $target);

    Mail::assertQueued(RecoveryLinkIssuedMail::class, fn (RecoveryLinkIssuedMail $mail) => $mail->hasTo('sam@example.org')
        && ! str_contains($mail->render(), $issued->plainToken));
});

it('announces nothing for an account without a confirmed address', function () {
    recoveryFor(User::factory()->create());

    Mail::assertNothingQueued();
});

/* --- B: who may do what --- */

it('asks for a fresh factor before a role is given or changed', function () {
    $target = User::factory()->create();
    $role = Role::create(['name' => 'helpers', 'guard_name' => Roles::GUARD]);

    ui($this->operator)->putJson("/users/{$target->id}/role", ['role' => 'operator'])
        ->assertForbidden()->assertJson(['action' => 'change_role']);
    ui($this->operator)->putJson("/roles/{$role->getKey()}", ['permissions' => ['audit.view']])
        ->assertForbidden()->assertJson(['action' => 'change_role']);
    expect($target->refresh()->hasRole(Roles::OPERATOR))->toBeFalse()
        ->and($role->refresh()->permissions)->toHaveCount(0);

    ui($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ChangeRole))
        ->put("/users/{$target->id}/role", ['role' => 'operator'])->assertSessionHasNoErrors();
    expect($target->refresh()->hasRole(Roles::OPERATOR))->toBeTrue();
});

it('asks for a fresh factor to make a role with administrative permissions, not for a plain one', function () {
    ui($this->operator)->postJson('/roles', ['name' => 'auditors', 'permissions' => ['audit.view']])
        ->assertForbidden()->assertJson(['action' => 'change_role']);
    ui($this->operator)->post('/roles', ['name' => 'readers', 'permissions' => ['catalog.browse']])
        ->assertSessionHasNoErrors();

    expect(Role::query()->whereIn('name', ['auditors', 'readers'])->pluck('name')->all())->toBe(['readers']);
});

it('asks for a fresh factor to switch the second factor for everybody off, not on', function () {
    everybodyNeedsMfa(true);
    withConfirmedTotp($this->operator);

    ui($this->operator)->putJson('/settings/sign-in', ['mfa_everybody' => false])
        ->assertForbidden()->assertJson(['action' => 'mfa_policy']);
    expect(app(MfaPolicy::class)->requiredForEverybody())->toBeTrue();

    ui($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::MfaPolicy))
        ->put('/settings/sign-in', ['mfa_everybody' => false])->assertSessionHasNoErrors();
    expect(app(MfaPolicy::class)->requiredForEverybody())->toBeFalse();
});

/* --- G-2 and B1: what a lock, a recovery and a demotion end --- */

it('ends sessions, remember-me and open links with a lock, and unlocking brings none back', function (bool $console) {
    $target = inviter();
    $target->forceFill(['remember_token' => 'remembered'])->save();
    $epoch = $target->sign_in_epoch;
    $issued = accessBy($target);
    $recovery = recoveryFor($target);
    $other = accessBy($this->operator);

    if ($console) {
        $this->artisan('tesserarr:user:lock', ['username' => $target->username])->assertSuccessful();
        $this->artisan('tesserarr:user:unlock', ['username' => $target->username])->assertSuccessful();
    } else {
        ui($this->operator)->post("/users/{$target->id}/lock")->assertSessionHasNoErrors();
        ui($this->operator)->delete("/users/{$target->id}/lock")->assertSessionHasNoErrors();
    }

    $target->refresh();
    expect($target->sign_in_epoch)->toBe($epoch + 1)
        ->and($target->remember_token)->toBeNull()
        ->and(revoked($issued))->toBeTrue()
        ->and(revoked($recovery))->toBeTrue()
        ->and(revoked($other))->toBeFalse();

    // A session from before the lock is over.
    $this->actingAs($target)->withSession([SignInEpoch::SESSION_KEY => 0])->get('/settings/profile')->assertRedirect(route('login'));
})->with(['interface' => false, 'console' => true]);

it('keeps one open recovery link per account: a newer one and a reset end the older', function () {
    $target = User::factory()->create();
    withConfirmedTotp($target);
    $first = recoveryFor($target);
    $second = recoveryFor($target);
    expect(revoked($first))->toBeTrue()->and(revoked($second))->toBeFalse();

    ui($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ResetFactors))
        ->postJson("/api/v1/app/users/{$target->id}/factors/reset", ['factor' => 'totp'])->assertSuccessful();

    expect(revoked($second))->toBeTrue()
        ->and(Invitation::query()->open()->where('for_user_id', $target->id)->count())->toBe(1);
});

it('takes the account back when a recovery link is redeemed', function () {
    $target = User::factory()->create();
    $target->forceFill(['remember_token' => 'remembered'])->save();
    $epoch = $target->sign_in_epoch;
    $target->createToken('script');
    $issued = links()->issue(Actor::cli('test'), InvitationKind::Recovery, $target);
    // A second open link, as a restore or an older release could leave one.
    $other = recoveryFor($target);
    DB::table('invitations')->where('id', $issued->invitation->id)->update(['revoked_at' => null]);

    links()->redeem($issued->plainToken, oidcClaim('back'), '192.0.2.1');

    $target->refresh();
    expect($target->sign_in_epoch)->toBe($epoch + 1)
        ->and($target->remember_token)->toBeNull()
        ->and($target->tokens()->count())->toBe(0)
        ->and(revoked($other))->toBeTrue();
});

it('revokes for good what a demoted account could not issue any more', function (string $path) {
    $role = Role::create(['name' => 'inviters', 'guard_name' => Roles::GUARD]);
    $role->syncPermissions(['invitations.create', 'catalog.browse', 'tokens.manage_own']);
    $issuer = User::factory()->create(['username' => 'ina']);
    $issuer->assignRole($role);
    $link = accessBy($issuer);
    $session = confirmedFor($this->operator, SecurityAction::ChangeRole);

    match ($path) {
        'interface' => ui($this->operator)->withSession($session)->put("/users/{$issuer->id}/role", ['role' => Roles::USER])->assertSessionHasNoErrors(),
        'console' => $this->artisan('tesserarr:role:assign', ['username' => 'ina', 'role' => Roles::USER])->assertSuccessful(),
        'role changed' => ui($this->operator)->withSession($session)->put("/roles/{$role->getKey()}", ['permissions' => ['catalog.browse']])->assertSessionHasNoErrors(),
        'role deleted' => ui($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ChangeRole))->delete("/roles/{$role->getKey()}")->assertSessionHasNoErrors(),
    };

    expect(revoked($link))->toBeTrue();
})->with(['interface', 'console', 'role changed', 'role deleted']);

it('judges a link a member made while the change of their role was under way', function () {
    $role = Role::create(['name' => 'Inviters', 'guard_name' => Roles::GUARD]);
    $role->syncPermissions(['invitations.create', 'catalog.browse', 'tokens.manage_own']);
    $member = User::factory()->create();
    $member->assignRole($role);
    $link = null;
    // The first lock on accounts comes after the members with links were read: only now does this one issue.
    DB::listen(function (QueryExecuted $query) use ($member, &$link): void {
        if ($link === null && str_contains($query->sql, 'from "users"') && (str_contains($query->sql, 'for update') || str_contains($query->sql, 'for share'))) {
            $link = false;
            $link = accessBy($member);
        }
    });

    ui($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ChangeRole))
        ->put("/roles/{$role->getKey()}", ['permissions' => ['catalog.browse', 'tokens.manage_own']])->assertSessionHasNoErrors();

    expect($link)->toBeInstanceOf(Invitation::class)->and(revoked($link))->toBeTrue();
});

it('keeps what the new role still allows', function () {
    $issuer = inviter();
    $link = accessBy($issuer);

    $this->artisan('tesserarr:role:assign', ['username' => $issuer->username, 'role' => Roles::OPERATOR])->assertSuccessful();

    expect(revoked($link))->toBeFalse();
});

it('offers to revoke the links an API access made when it is revoked', function (bool $withLinks) {
    $token = $this->operator->createToken('bot', ['invitations.create'])->accessToken;
    $link = links()->issue(Actor::token($token, $this->operator))->invitation;

    ui($this->operator)->deleteJson("/api/v1/app/tokens/{$token->getKey()}".($withLinks ? '?revoke_invitations=1' : ''))->assertNoContent();

    expect(revoked($link))->toBe($withLinks);
})->with(['with its links' => true, 'the access alone' => false]);

it('ends the other sessions with a new password and keeps this one and the API accesses', function () {
    $user = User::factory()->create(['password' => 'the-old-password-1']);
    $user->forceFill(['remember_token' => 'remembered'])->save();
    $epoch = $user->sign_in_epoch;
    $user->createToken('script');

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::ChangePassword))->put('/settings/password', [
        'current_password' => 'the-old-password-1',
        'password' => 'a-new-password-of-length-2',
        'password_confirmation' => 'a-new-password-of-length-2',
    ])->assertSessionHasNoErrors();

    $user->refresh();
    expect($user->sign_in_epoch)->toBe($epoch + 1)
        ->and($user->remember_token)->toBeNull()
        ->and($user->tokens()->count())->toBe(1)
        ->and(session(SignInEpoch::SESSION_KEY))->toBe($epoch + 1);
});

it('lets only who may revoke invitations take those of another account along with its access', function (bool $may) {
    $issuer = inviter();
    $token = $issuer->createToken('bot', ['invitations.create'])->accessToken;
    $link = links()->issue(Actor::token($token, $issuer))->invitation;
    $permissions = [Permission::TokensManageAll, Permission::CatalogBrowse];
    $manager = staff(...($may ? [...$permissions, Permission::InvitationsRevoke] : $permissions));

    $response = ui($manager)->deleteJson("/api/v1/app/admin/tokens/{$token->getKey()}?revoke_invitations=1");

    $may ? $response->assertNoContent() : $response->assertForbidden();
    expect(revoked($link))->toBe($may)
        ->and($issuer->tokens()->count())->toBe($may ? 0 : 1)
        ->and(AuditEntry::query()->where('action', 'token.revoke')->where('outcome', AuditOutcome::Denied->value)->count())->toBe($may ? 0 : 1);
    // Without the box the access goes, as before.
    if (! $may) {
        ui($manager)->deleteJson("/api/v1/app/admin/tokens/{$token->getKey()}")->assertNoContent();
        expect(revoked($link))->toBeFalse();
    }
})->with(['may revoke invitations' => true, 'may not' => false]);

it('lets the console take the invitations of any access along', function () {
    $token = $this->operator->createToken('bot', ['invitations.create'])->accessToken;
    $link = links()->issue(Actor::token($token, $this->operator))->invitation;

    $this->artisan('tesserarr:token:revoke', ['id' => $token->getKey(), '--revoke-invitations' => true])->assertSuccessful();

    expect(revoked($link))->toBeTrue();
});

it('offers the box of another account\'s access only to who may revoke invitations', function (bool $may) {
    $issuer = inviter();
    $token = $issuer->createToken('bot', ['invitations.create'])->accessToken;
    links()->issue(Actor::token($token, $issuer));
    $permissions = [Permission::TokensManageAll, Permission::CatalogBrowse];
    $manager = staff(...($may ? [...$permissions, Permission::InvitationsRevoke] : $permissions));
    withConfirmedTotp($manager);
    everybodyNeedsMfa(false);

    $page = $this->actingAs($manager)->get(route('tokens.index'))->assertOk();

    $page->assertInertia(fn (Assert $inertia) => $inertia->where('tokens.0.open_invitations', $may ? 1 : 0));
})->with(['may revoke invitations' => true, 'may not' => false]);

it('makes an access invitation through the token API whatever account is named', function () {
    $target = User::factory()->create();
    $token = $this->operator->createToken('bot', ['invitations.create', 'users.manage'])->plainTextToken;

    $this->withToken($token)->postJson('/api/v1/invitations', ['user' => $target->id])->assertCreated();

    expect(Invitation::query()->sole()->kind)->toBe(InvitationKind::Access)
        ->and(Invitation::query()->sole()->for_user_id)->toBeNull();
});

/* --- a session never takes a number that another change raised --- */

it('does not carry a session past a change that commits while the password is changed', function () {
    $user = User::factory()->create(['password' => 'the-old-password-1']);
    $raised = false;
    $epoch = $user->sign_in_epoch;
    Event::listen(TransactionCommitted::class, function () use ($user, $epoch, &$raised): void {
        // Somebody else raises the number right after the change of the password.
        if (! $raised && (int) DB::table('users')->where('id', $user->id)->value('sign_in_epoch') === $epoch + 1) {
            $raised = true;
            SignInEpoch::raise(User::query()->findOrFail($user->id));
        }
    });

    $this->actingAs($user)->withSession(confirmedFor($user, SecurityAction::ChangePassword))->put('/settings/password', [
        'current_password' => 'the-old-password-1',
        'password' => 'a-new-password-of-length-2',
        'password_confirmation' => 'a-new-password-of-length-2',
    ])->assertSessionHasNoErrors();

    expect($raised)->toBeTrue()->and(session(SignInEpoch::SESSION_KEY))->toBe($epoch + 1);
    $this->get('/settings/profile')->assertRedirect(route('login'));
});

/* --- a new address --- */

function confirmTokenFor(User $user, string $address): string
{
    app(EmailConfirmation::class)->request($user, $address, Actor::cli('test'));
    $token = '';
    Mail::assertQueued(ConfirmEmailMail::class, function (ConfirmEmailMail $mail) use ($address, &$token) {
        if ($mail->hasTo($address)) {
            $token = substr($mail->url, (int) strrpos($mail->url, '#') + 1);
        }

        return $mail->hasTo($address);
    });

    return $token;
}

it('ends open recovery links when the address is replaced, and not for a first address', function () {
    $first = User::factory()->create();
    $kept = recoveryFor($first);
    app(EmailConfirmation::class)->confirm(confirmTokenFor($first, 'first@example.org'));

    $moving = User::factory()->withConfirmedEmail('old@example.org')->create();
    $sent = recoveryFor($moving);
    app(EmailConfirmation::class)->confirm(confirmTokenFor($moving, 'new@example.org'));

    expect(revoked($kept))->toBeFalse()->and(revoked($sent))->toBeTrue();
    Mail::assertQueued(EmailChangeRequestedMail::class, fn (EmailChangeRequestedMail $mail) => $mail->hasTo('old@example.org'));
});

it('takes the queued recovery mail out of the queue when the address is replaced, and keeps the notice', function () {
    Mail::swap($this->realMail);
    config(['queue.default' => 'database']);
    $user = User::factory()->withConfirmedEmail('old@example.org')->create();
    $link = links()->issue(Actor::cli('test'), InvitationKind::Recovery, $user);
    Mail::to('old@example.org')->queue((new RecoveryInvitationMail($link->url, 'soon', 'Tesserarr', $user->username))->forAccount($user->id));
    Mail::to('old@example.org')->queue((new EmailChangeRequestedMail($user->username))->forAccount($user->id));
    $before = DB::table('jobs')->count();

    DB::table('users')->where('id', $user->id)->update(['pending_email' => $user->getRawOriginal('email'), 'pending_email_bidx' => 'next', 'pending_email_reserved_until' => now()->addDay()]);
    DB::table('account_email_claims')->insert(['bidx' => 'next', 'user_id' => $user->id, 'kind' => 'pending', 'reserved_until' => now()->addDay()]);
    DB::table('email_confirmations')->insert(['user_id' => $user->id, 'email_bidx' => 'next', 'token_hash' => hash('sha256', 'the-token'), 'expires_at' => now()->addHour(), 'created_at' => now()]);
    app(EmailConfirmation::class)->confirm('the-token');

    expect(DB::table('jobs')->count())->toBe($before - 1);
});

it('confirms no address for a locked account', function () {
    $user = User::factory()->create();
    $token = confirmTokenFor($user, 'late@example.org');
    $user->forceFill(['locked_at' => now()])->save();

    expect(fn () => app(EmailConfirmation::class)->confirm($token))->toThrow(InvalidConfirmationLink::class)
        ->and($user->refresh()->email_confirmed_at)->toBeNull();
});

/* --- G-3: how long an address can be held --- */

it('holds an address for 24 hours from the first time, however often the account switches', function () {
    $this->freezeSecond();
    $user = User::factory()->create();
    $service = app(EmailConfirmation::class);
    $service->request($user, 'wanted@example.org', Actor::cli('test'));
    $end = $user->refresh()->pending_email_reserved_until;

    $this->travel(20)->hours();
    $service->request($user, 'other@example.org', Actor::cli('test'));
    $service->request($user, 'wanted@example.org', Actor::cli('test'));
    expect($user->refresh()->pending_email_reserved_until?->equalTo($end))->toBeTrue();

    $this->travel(5)->hours();
    $service->releaseExpired(Actor::cli('test'));
    expect(fn () => $service->request($user, 'wanted@example.org', Actor::cli('test')))->toThrow(EmailReservationBlocked::class);

    $this->travel(24)->hours();
    $service->request($user, 'wanted@example.org', Actor::cli('test'));
});

it('makes the account wait after an operator released the address', function () {
    $user = User::factory()->create();
    $service = app(EmailConfirmation::class);
    $service->request($user, 'wanted@example.org', Actor::cli('test'));
    $service->release($user, Actor::cli('test'));

    expect(fn () => $service->request($user, 'wanted@example.org', Actor::cli('test')))->toThrow(EmailReservationBlocked::class);
    // Somebody else may have it at once.
    $service->request(User::factory()->create(), 'wanted@example.org', Actor::cli('test'));
});

it('lets the account ask again once the wait after a release is over', function () {
    $user = User::factory()->create();
    $service = app(EmailConfirmation::class);
    $service->request($user, 'wanted@example.org', Actor::cli('test'));
    $this->travel(1)->hours();
    $service->release($user, Actor::cli('test'));

    $this->travel(25)->hours();
    $service->request($user, 'wanted@example.org', Actor::cli('test'));

    expect($user->refresh()->pending_email)->toBe('wanted@example.org');
    // The new reservation counts from now, and a release blocks again.
    $service->release($user, Actor::cli('test'));
    expect(fn () => $service->request($user, 'wanted@example.org', Actor::cli('test')))->toThrow(EmailReservationBlocked::class);
});

it('knows the reservations made before the history was kept', function () {
    $user = User::factory()->create();
    $service = app(EmailConfirmation::class);
    $service->request($user, 'wanted@example.org', Actor::cli('test'));
    Schema::drop('email_reservation_history');
    (require database_path('migrations/2026_12_30_100000_create_email_reservation_history.php'))->up();

    $service->release($user, Actor::cli('test'));

    expect(fn () => $service->request($user, 'wanted@example.org', Actor::cli('test')))->toThrow(EmailReservationBlocked::class);
});

it('keeps the wait for an address asked for again after the key changed', function () {
    $user = User::factory()->create();
    $service = app(EmailConfirmation::class);
    $service->request($user, 'wanted@example.org', Actor::cli('test'));
    $service->request($user, 'other@example.org', Actor::cli('test'));
    $old = (string) config('tesserarr.pii.blind_index_key');
    config(['tesserarr.pii.blind_index_key' => str_repeat('n', 32), 'tesserarr.pii.blind_index_previous_key' => $old]);
    app()->forgetInstance(PiiKeys::class);

    $service = app(EmailConfirmation::class);
    $service->request($user, 'wanted@example.org', Actor::cli('test'));
    $service->release($user, Actor::cli('test'));

    expect(fn () => $service->request($user, 'wanted@example.org', Actor::cli('test')))->toThrow(EmailReservationBlocked::class);
});

it('keeps the wait when the blind index key changes', function () {
    $user = User::factory()->create();
    $service = app(EmailConfirmation::class);
    $service->request($user, 'wanted@example.org', Actor::cli('test'));
    $old = (string) config('tesserarr.pii.blind_index_key');
    config(['tesserarr.pii.blind_index_key' => str_repeat('n', 32), 'tesserarr.pii.blind_index_previous_key' => $old]);
    app()->forgetInstance(PiiKeys::class);
    $this->artisan('tesserarr:pii:rotate')->assertSuccessful();

    app(EmailConfirmation::class)->release($user, Actor::cli('test'));
    config(['tesserarr.pii.blind_index_previous_key' => null]);
    app()->forgetInstance(PiiKeys::class);

    expect(fn () => app(EmailConfirmation::class)->request($user, 'wanted@example.org', Actor::cli('test')))->toThrow(EmailReservationBlocked::class);
});

it('takes the account back although an API access is revoked at the same moment', function () {
    $target = User::factory()->create();
    $token = $target->createToken('script')->accessToken;
    $issued = links()->issue(Actor::user($this->operator), InvitationKind::Recovery, $target);
    $gone = false;
    $epoch = $target->sign_in_epoch;
    // Right after the recovery read the accesses, somebody else takes this one away.
    DB::listen(function (QueryExecuted $query) use ($token, &$gone): void {
        if (! $gone && str_starts_with($query->sql, 'select * from "personal_access_tokens"') && str_contains($query->sql, 'order by')) {
            $gone = true;
            DB::table('personal_access_tokens')->where('id', $token->getKey())->delete();
        }
    });

    links()->redeem($issued->plainToken, oidcClaim('back'), '192.0.2.1');

    expect($gone)->toBeTrue()->and($target->refresh()->sign_in_epoch)->toBe($epoch + 1);
});

/* --- I-1: `mail.without_key` holds for every mail --- */

it('asks for no address it could only mail unencrypted', function () {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, WithoutKeyPolicy::Withhold->value, Actor::cli('test'));
    $user = User::factory()->create();

    expect(fn () => app(EmailConfirmation::class)->request($user, 'plain@example.org', Actor::user($user)))->toThrow(EmailKeyRequired::class)
        ->and($user->refresh()->pending_email)->toBeNull()
        ->and(DB::table('account_email_claims')->count())->toBe(0);
    Mail::assertNothingQueued();

    $user->forceFill(['pgp_public_key' => TestKeys::pair()[0]])->save();
    app(EmailConfirmation::class)->request($user, 'plain@example.org', Actor::user($user));
    Mail::assertQueued(ConfirmEmailMail::class);
});

it('withholds a notice without a link as well', function () {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, WithoutKeyPolicy::Withhold->value, Actor::cli('test'));

    recoveryFor(User::factory()->withConfirmedEmail('sam@example.org')->create());

    WithheldNotice::assert('withhold');
});

/* --- the first run --- */

it('lets the operator in after strangers were refused, and counts refusals only', function () {
    $this->operator->delete();
    $code = app(SetupCode::class)->issue(Actor::cli('test'));

    foreach (range(1, 25) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->post('/setup', ['code' => 'wrong']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/setup', ['code' => $code])->assertRedirect(route('setup.show'));
});

it('still redeems nothing for an address that used its five tries', function () {
    $this->operator->delete();
    app(SetupCode::class)->issue(Actor::cli('test'));

    foreach (range(1, 5) as $i) {
        $this->post('/setup', ['code' => 'wrong']);
    }

    $this->post('/setup', ['code' => 'wrong'])->assertTooManyRequests();
});

it('refuses a link of a locked issuer as before', function () {
    $issuer = inviter();
    $issued = links()->issue(Actor::user($issuer));
    $issuer->forceFill(['locked_at' => now()])->save();

    expect(fn () => links()->redeem($issued->plainToken, oidcClaim('x'), '192.0.2.1'))->toThrow(InvitationNotRedeemable::class);
});

/* --- review of #325: one way to contain an account --- */

it('drops an address waiting for its link, and a sign-in method being linked, when the account is contained', function (string $way) {
    $user = User::factory()->withConfirmedEmail('old@example.org')->create();
    $token = confirmTokenFor($user, 'thief@example.org');
    DB::table('link_intents')->insert(['user_id' => $user->id, 'session_id_hash' => str_repeat('a', 64), 'target_method' => 'oidc', 'token_hash' => str_repeat('b', 64), 'expires_at' => now()->addHour()]);

    if ($way === 'locked') {
        ui($this->operator)->post("/users/{$user->id}/lock")->assertSessionHasNoErrors()->assertRedirect();
        ui($this->operator)->delete("/users/{$user->id}/lock")->assertSessionHasNoErrors();
    } else {
        links()->redeem(links()->issue(Actor::cli('test'), InvitationKind::Recovery, $user)->plainToken, oidcClaim('back'), '192.0.2.1');
    }

    expect($user->refresh()->pending_email)->toBeNull()
        ->and(DB::table('link_intents')->where('user_id', $user->id)->whereNull('used_at')->count())->toBe(0)
        ->and(fn () => app(EmailConfirmation::class)->confirm($token))->toThrow(InvalidConfirmationLink::class);
})->with(['locked', 'recovered']);

it('revokes the invitations the account issued when a recovery link is redeemed', function (string $way) {
    $user = inviter();
    $issued = accessBy($user);
    $recovery = links()->issue(Actor::cli('test'), InvitationKind::Recovery, $user);
    expect(revoked($issued))->toBeFalse();

    $claim = oidcClaim('back-'.$way);
    if ($way === 'known identity') {
        // Not an account the identity is new to: the redemption takes the other path (adopt).
        $user->identities()->create(['method' => $claim->method, 'provider_key' => $claim->providerKey, 'subject' => $claim->subject]);
    }
    links()->redeem($recovery->plainToken, $claim, '192.0.2.1');

    expect(revoked($issued))->toBeTrue()
        ->and(AuditEntry::query()->where('action', 'invitation.revoke')->latest('id')->first()?->context['reason'] ?? null)->toBe('account_recovered');
})->with(['new identity', 'known identity']);

/** The session id a response hands to the browser. */
function sessionIdOf(TestResponse $response): string
{
    return (string) $response->getCookie((string) config('session.cookie'))?->getValue();
}

it('gives the session a new id when what it proved or may do changes', function (string $step) {
    $user = User::factory()->create();
    $old = str_repeat('s', 40);
    if ($step === 'factor removed') {
        withConfirmedTotp($user);
    }
    // With credentials: a JSON request of the test sends no cookie otherwise.
    $request = fn () => test()->actingAs($user)->withCredentials()->withCookie((string) config('session.cookie'), $old);

    $response = match ($step) {
        'password changed' => $request()->withSession(confirmedFor($user, SecurityAction::ChangePassword))->put(route('user-password.update'), ['current_password' => 'password', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']),
        'confirmed' => $request()->postJson('/confirmation/setup_totp/password', ['password' => 'password']),
        'factor removed' => $request()->withSession(confirmedFor($user, ...SecurityAction::cases()))->deleteJson('/user/two-factor-authentication'),
    };

    $response->assertSessionHasNoErrors();
    expect($response->status())->toBeLessThan(400)
        ->and(sessionIdOf($response))->not->toBe('')->not->toBe($old);
})->with(['password changed', 'confirmed', 'factor removed']);

it('ends a copy of the session cookie with the password change', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $cookie = (string) config('session.cookie');
    $old = sessionIdOf($this->post('/login', ['login' => $user->username, 'password' => 'password']));

    app('auth')->forgetGuards();
    $response = $this->withSession(confirmedFor($user, SecurityAction::ChangePassword))->withCookie($cookie, $old)->put(route('user-password.update'), ['current_password' => 'password', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']);
    $response->assertSessionHasNoErrors()->assertRedirect();
    expect($user->fresh()->password)->not->toBe($user->password);
    $new = sessionIdOf($response);

    expect($old)->not->toBe('')->and($new)->not->toBe($old)
        ->and(DB::table('sessions')->where('id', $old)->exists())->toBeFalse();
    app('auth')->forgetGuards();
    // The test keeps one session store for every request: emptied, so only the cookie counts.
    app('session')->driver()->flush();
    $this->withCookie($cookie, $old)->get('/account')->assertRedirect(route('login'));
});

it('drops a waiting second-factor question when the account is contained or gets a new password', function (bool $contained) {
    $user = User::factory()->create();
    $secret = withConfirmedTotp($user);
    $this->post('/login', ['login' => $user->username, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
    if ($contained) {
        SignInEpoch::raise(User::query()->findOrFail($user->id));
    }

    $this->post('/two-factor-challenge', ['code' => totpCode($secret)]);

    expect(auth()->check())->toBe(! $contained);
})->with(['contained' => true, 'nothing changed' => false]);

it('takes back a remember-me cookie written by a sign-in that started before the change', function (bool $raised) {
    $stale = User::factory()->create();
    $stale->forceFill(['remember_token' => null])->save();
    $stale->refresh();
    if ($raised) {
        SignInEpoch::raise(User::query()->findOrFail($stale->id));
    }
    request()->setLaravelSession(app('session.store'));

    auth()->guard('web')->login($stale, true);

    expect(DB::table('users')->where('id', $stale->id)->value('remember_token') === null)->toBe($raised);
})->with(['raised in between' => true, 'nothing changed' => false]);

it('takes the right setup code however many codes strangers got wrong', function () {
    $this->operator->delete();
    $code = app(SetupCode::class)->issue(Actor::cli('test'));
    foreach (range(1, 300) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "2001:db8:{$i}::1"])->post('/setup', ['code' => 'wrong']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/setup', ['code' => 'wrong'])->assertTooManyRequests();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])->post('/setup', ['code' => $code])->assertRedirect(route('setup.show'));
});

it('closes the live connections only once a recovery inside another transaction has committed', function () {
    $user = User::factory()->create();
    $recovery = links()->issue(Actor::cli('test'), InvitationKind::Recovery, $user);
    $closed = [];
    $pusher = Mockery::mock(Pusher\Pusher::class);
    $pusher->shouldReceive('terminateUserConnections')->andReturnUsing(function (string $id) use (&$closed): object {
        $closed[] = (int) $id;

        return new stdClass;
    });
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('connection')->andReturn(new PusherBroadcaster($pusher));
    app()->instance(Factory::class, $factory);

    DB::transaction(function () use ($recovery, &$closed): void {
        links()->redeem($recovery->plainToken, oidcClaim('nested'), '192.0.2.1');
        expect($closed)->toBe([]);
    });

    expect($closed)->toBe([$user->id]);
});

it('asks for a fresh factor before a role is deleted', function () {
    $role = Role::create(['name' => 'leavers', 'guard_name' => Roles::GUARD]);

    ui($this->operator)->deleteJson("/roles/{$role->getKey()}")->assertForbidden()->assertJson(['action' => 'change_role']);
    expect(Role::query()->whereKey($role->getKey())->exists())->toBeTrue();
});

it('sets the first PGP key with the password, only for an account without factor and address', function (string $account, bool $allowed) {
    $user = match ($account) {
        'new', 'replacing' => User::factory()->create(),
        'with address' => User::factory()->withConfirmedEmail('sam@example.org')->create(),
    };
    if ($account === 'replacing') {
        $user->forceFill(['pgp_public_key' => TestKeys::pair()[0]])->save();
    }

    $response = ui($user)->postJson('/confirmation/pgp_key/password', ['password' => 'password']);

    $response->assertStatus($allowed ? 200 : 403);
})->with([['new', true], ['with address', false], ['replacing', false]]);

// The names shown for the ids are tested with the rules (tests/Feature/Catalog/GrantBulkTest.php).
it('writes no username into the log, only the account id', function () {
    $friend = User::factory()->create(['username' => 'zelda-friend']);
    $share = indexedShare(['Serien', 'Filme'], 'Logged');
    ui($this->operator)->postJson("/api/v1/app/shares/{$share->id}/grants/bulk", ['paths' => ['Serien', 'Filme'], 'action' => 'grant', 'audience' => 'user', 'user_id' => $friend->id])->assertOk();
    ui($this->operator)->deleteJson('/api/v1/app/grants/'.Grant::query()->where('user_id', $friend->id)->value('id'))->assertOk();
    ui($friend)->patch(route('profile.update'), ['username' => 'zelda-renamed', 'display_name' => 'Zelda'])->assertSessionHasNoErrors();
    ui(staff(Permission::UsersManage))->deleteJson("/users/{$this->operator->id}");

    $logged = AuditEntry::query()->get()->map(fn (AuditEntry $entry) => json_encode($entry->context))->implode("\n");

    expect($logged)->not->toContain('zelda')->not->toContain('"op"');
});

/* --- nothing lasting is issued with a session that ends meanwhile --- */

it('issues nothing when the account is taken back while the request runs', function (string $what) {
    $share = indexedShare(['Serien'], 'Late');
    $friend = User::factory()->create();
    $rule = Grant::query()->create(['media_share_id' => $share->id, 'relative_path' => 'Serien', 'user_id' => $friend->id]);
    $count = fn () => [Invitation::query()->count(), Grant::query()->count(), DB::table('satellites')->count(), Role::query()->count(), $friend->fresh()?->getRoleNames()->all()];
    $before = $count();
    $raised = false;
    Event::listen(TransactionBeginning::class, function () use (&$raised): void {
        // The request is past its sign-in check; the change commits before its own transaction takes a lock.
        if (! $raised) {
            $raised = true;
            SignInEpoch::raise(User::query()->findOrFail($this->operator->id));
        }
    });
    $request = ui($this->operator)->withSession(confirmedFor($this->operator, ...SecurityAction::cases()));

    $response = match ($what) {
        'invitation' => $request->postJson('/api/v1/app/invitations', []),
        'grant' => $request->postJson("/api/v1/app/shares/{$share->id}/grants/bulk", ['paths' => ['Serien'], 'action' => 'grant', 'audience' => 'all']),
        'satellite' => $request->postJson('/api/v1/app/satellites', ['name' => 'Late NAS']),
        'role' => $request->postJson('/roles', ['name' => 'late', 'permissions' => ['catalog.browse']]),
        'role given' => $request->putJson("/users/{$friend->id}/role", ['role' => Roles::OPERATOR]),
        'grant removed' => $request->deleteJson("/api/v1/app/grants/{$rule->id}"),
    };

    expect($raised)->toBeTrue()
        ->and($response->status())->toBe(401)
        ->and($count())->toBe($before);
})->with(['invitation', 'grant', 'satellite', 'role', 'role given', 'grant removed']);

/* --- an authenticator app that was only begun --- */

it('drops an authenticator app that was only begun when the account is taken back', function (string $way, bool $confirmedApp) {
    $user = User::factory()->create();
    if ($confirmedApp) {
        withConfirmedTotp($user);
    }
    DB::table('users')->where('id', $user->id)->update([$confirmedApp ? 'two_factor_pending_secret' : 'two_factor_secret' => encrypt('BEGUNBYSOMEBODY')]);
    $kept = $confirmedApp ? DB::table('users')->where('id', $user->id)->value('two_factor_secret') : null;

    match ($way) {
        'locked' => ui($this->operator)->post("/users/{$user->id}/lock")->assertSessionHasNoErrors(),
        'recovered' => links()->redeem(links()->issue(Actor::cli('test'), InvitationKind::Recovery, $user)->plainToken, oidcClaim('totp'), '192.0.2.1', factorAcknowledged: true),
        'password changed' => ui($user)->withSession(confirmedFor($user, SecurityAction::ChangePassword))->put(route('user-password.update'), ['current_password' => 'password', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])->assertSessionHasNoErrors(),
        'restored' => DB::transaction(fn () => app(EndAccess::class)->apply(DB::connection())),
    };

    $row = DB::table('users')->where('id', $user->id)->first(['two_factor_secret', 'two_factor_pending_secret']);
    expect($row->two_factor_pending_secret)->toBeNull()
        ->and($row->two_factor_secret)->toBe($kept);
})->with(['locked', 'recovered', 'password changed', 'restored'])->with(['first app' => false, 'next to a confirmed one' => true]);

it('makes a new secret for every set-up and shows it only to the session that began it', function (bool $replace) {
    $user = User::factory()->create();
    if ($replace) {
        withConfirmedTotp($user);
    }
    $signedIn = fn () => ui($user)->withSession(confirmedFor($user, ...SecurityAction::cases()));
    $begin = function () use ($signedIn, $replace): string {
        $signedIn()->postJson('/user/two-factor-authentication', $replace ? ['force' => true] : [])->assertSuccessful();

        return (string) $signedIn()->getJson('/user/two-factor-secret-key')->assertOk()->json('secretKey');
    };
    $first = $begin();
    $current = $begin();
    expect($current)->not->toBe($first);

    // Another session started anew since: what stands now was not begun here (another session has to start its own
    // set-up before it may read or confirm anything, RequireConfirmation).
    $theirs = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    DB::table('users')->where('id', $user->id)->update([$replace ? 'two_factor_pending_secret' : 'two_factor_secret' => Fortify::currentEncrypter()->encrypt($theirs)]);

    // The signed-in model of the test is read again, as a new request would.
    ui($user->refresh())->getJson('/user/two-factor-secret-key')->assertNotFound();
    ui($user)->getJson('/user/two-factor-qr-code')->assertNotFound();
    ui($user)->postJson('/user/confirmed-two-factor-authentication', ['code' => totpCode($theirs)])->assertUnprocessable();
})->with(['first app' => false, 'replacing' => true]);

it('locks the links of an account before the account when it takes a known identity back', function () {
    $user = inviter();
    accessBy($user);
    $recovery = links()->issue(Actor::cli('test'), InvitationKind::Recovery, $user);
    $claim = oidcClaim('order');
    $user->identities()->create(['method' => $claim->method, 'provider_key' => $claim->providerKey, 'subject' => $claim->subject]);
    $locks = [];
    // What the attempt before the collision locked was let go with its savepoint: only what comes after counts.
    Event::listen(TransactionRolledBack::class, function () use (&$locks): void {
        $locks = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from "(invitations|users)".*for (update|share)/', $query->sql, $found) === 1) {
            $locks[] = $found[1];
        }
    });

    links()->redeem($recovery->plainToken, $claim, '192.0.2.1');

    expect($locks[0] ?? null)->toBe('invitations')->and($locks)->toContain('users');
});
