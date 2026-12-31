<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Roles;
use App\Mail\RecipientKey;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Privacy\EmailClaimThrottled;
use App\Privacy\EmailConfirmation;
use App\Privacy\EmailKeyUnusable;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\Support\Mail\SmtpSink;
use Tests\Support\Mail\TestKeys;

use function Tests\Support\readySmtpAccount;

/*
| Mail to an account with a stored PGP key (task 10a, fix round 1): the
| confirmation link and the change notice go out encrypted to the key. A key
| that stopped encrypting since it was stored (expired, revoked) is noticed
| before anything is queued: the request is refused with a hint, logged as
| denied with the reason, and no "link sent" is reported — the mail would
| otherwise fail in the worker where nobody sees it.
*/

beforeEach(function () {
    config(['mail.default' => 'tesserarr', 'queue.default' => 'database']);
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::cli('test'));
    $this->base = (int) (AuditEntry::query()->max('id') ?? 0);
});

/** An account with $public stored as its key, as the key page stores it: with what the key says of itself. */
function accountWithKey(string $public, ?User $user = null): User
{
    $user ??= User::factory()->create();
    $user->forceFill(['pgp_public_key' => trim($public), 'pgp_key_facts' => json_encode(RecipientKey::factsOf($public)?->toArray())])->save();

    return $user;
}

it('sends the confirmation link through the queue encrypted to the account key', function () {
    $sink = new SmtpSink;
    readySmtpAccount($sink->port);
    [$public] = TestKeys::pair();
    $user = accountWithKey($public);

    $this->actingAs($user)->from('/account')->put('/account/email', ['email' => 'sam@example.invalid'])
        ->assertSessionHasNoErrors()->assertRedirect('/account');
    // The job is really queued (after the commit of the request) and run.
    expect(DB::table('jobs')->count())->toBe(1);
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);
    $received = (string) $sink->received();
    $sink->stop();

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and($received)->toContain('multipart/encrypted')->toContain('BEGIN PGP MESSAGE')
        ->not->toContain('/email/confirm');
});

it('refuses a confirmation link while the account key no longer encrypts', function (string $kind) {
    $sink = new SmtpSink;
    readySmtpAccount($sink->port);
    [$public] = TestKeys::pair($kind);
    $user = accountWithKey($public);

    $this->actingAs($user)->from('/account')->put('/account/email', ['email' => 'sam@example.invalid'])
        ->assertRedirect('/account')
        ->assertSessionHasErrors(['email' => __('account.email.key_unusable.own')])
        ->assertSessionMissing('inertia.flash_data');
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--stop-when-empty' => true]);
    $sink->stop();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('account_email_claims')->count())->toBe(0)
        ->and($user->fresh()->pending_email)->toBeNull();
    $entry = AuditEntry::query()->where('id', '>', $this->base)->where('action', AuditAction::EmailRequested->value)->sole();
    expect($entry->outcome)->toBe(AuditOutcome::Denied)
        ->and($entry->context)->toEqualCanonicalizing(['reason' => 'key_invalid', 'key' => $kind]);
})->with(['expired', 'revoked']);

// The stored key is checked before the transaction of the request; inside it, only that the key is still the one
// checked. $authorise runs first inside: it stands for whoever replaces the key in between.
it('checks again when the key was replaced between its check and the lock of the account', function () {
    readySmtpAccount(25);
    [$public] = TestKeys::pair();
    [$expired] = TestKeys::pair('expired');
    $user = accountWithKey($public);
    $attempts = 0;

    $request = function () use ($user, $expired, &$attempts): void {
        app(EmailConfirmation::class)->request($user, 'sam@example.invalid', Actor::user($user), function () use ($user, $expired, &$attempts): void {
            if (++$attempts === 1) {
                $user->fresh()->forceFill(['pgp_public_key' => trim($expired)])->save();
            }
        });
    };

    expect($request)->toThrow(EmailKeyUnusable::class)
        ->and($attempts)->toBe(2)
        ->and($user->fresh()->pending_email)->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('sends no link while the key is replaced again and again', function () {
    readySmtpAccount(25);
    [$public] = TestKeys::pair();
    $user = accountWithKey($public);
    $attempts = 0;

    $request = function () use ($user, $public, &$attempts): void {
        app(EmailConfirmation::class)->request($user, 'sam@example.invalid', Actor::user($user), function () use ($user, $public, &$attempts): void {
            $attempts++;
            // The same key written anew: the column holds another ciphertext.
            $user->fresh()->forceFill(['pgp_public_key' => trim($public).str_repeat("\n", $attempts)])->save();
        });
    };

    expect($request)->toThrow(EmailKeyUnusable::class, __('account.email.key_changed'))
        ->and($attempts)->toBe(3)
        ->and($user->fresh()->pending_email)->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('tells an operator that the account key no longer encrypts', function () {
    readySmtpAccount(25);
    [$public] = TestKeys::pair('expired');
    $user = accountWithKey($public);
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::AccountEmail))->from("/users/{$user->id}")->put("/users/{$user->id}/email", ['email' => 'sam@example.invalid'])
        ->assertSessionHasErrors(['email' => __('account.email.key_unusable.other')]);
    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::AccountEmail))->putJson("/users/{$user->id}/email", ['email' => 'sam@example.invalid'])
        ->assertStatus(409)->assertJsonPath('error', 'account_key_unusable');

    expect(DB::table('jobs')->count())->toBe(0);
});

it('shows on the account page whether the stored key still encrypts', function (string $kind, string $state) {
    readySmtpAccount(25);
    [$public] = TestKeys::pair($kind);
    $user = accountWithKey($public);

    $this->actingAs($user)->get('/account')->assertInertia(fn (Assert $page) => $page
        ->where('pgp.fingerprint', RecipientKey::factsOf($public)?->fingerprint)
        ->where('pgp.state', $state));
})->with([
    'usable' => ['normal', 'usable'],
    'expired' => ['expired', 'expired'],
    'revoked' => ['revoked', 'revoked'],
]);

it('names no key state for an account without a key', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/account')->assertInertia(fn (Assert $page) => $page
        ->where('pgp.fingerprint', null)->where('pgp.state', null));
});

it('answers a caller without the permissions of the account the same, whatever its key', function (string $kind) {
    readySmtpAccount(25);
    $manager = User::factory()->withRole(Roles::USER)->create();
    $role = Role::query()->create(['name' => 'manager', 'guard_name' => Roles::GUARD]);
    $role->givePermissionTo(['users.view', 'users.manage']);
    $manager->syncRoles([$role]);
    [$public] = TestKeys::pair($kind);
    $target = accountWithKey($public, User::factory()->operator()->create());

    $response = $this->actingAs($manager)->withSession(confirmedFor($manager, SecurityAction::AccountEmail))->putJson("/users/{$target->id}/email", ['email' => 'hijack@example.invalid']);

    $response->assertForbidden()->assertJsonPath('error', 'privilege_escalation');
    expect($response->json('message'))->not->toContain('PGP')
        ->and(AuditEntry::query()->where('id', '>', $this->base)->where('action', AuditAction::EmailRequested->value)->exists())->toBeFalse();
})->with(['normal', 'expired', 'revoked']);

it('throttles before it looks at the key', function () {
    readySmtpAccount(25);
    [$public] = TestKeys::pair('expired');
    $user = accountWithKey($public);
    for ($i = 0; $i < EmailConfirmation::CHECKS_PER_HOUR; $i++) {
        RateLimiter::hit('email-claim:'.$user->id, 3600);
    }

    expect(fn () => app(EmailConfirmation::class)->request($user, 'sam@example.invalid', Actor::user($user)))
        ->toThrow(EmailClaimThrottled::class);
    expect(AuditEntry::query()->where('id', '>', $this->base)->where('action', AuditAction::EmailRequested->value)->exists())->toBeFalse();
});
