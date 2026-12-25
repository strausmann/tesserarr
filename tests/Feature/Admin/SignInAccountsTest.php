<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Mfa\MfaPolicy;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/*
| "Konten und Einladungen" of the sign-in settings (P14, Settings-Auth.dc.html): the switch for the address of an
| account is the setting `email.allowed`; the page says what else keeps an address out, and shows the invitation
| period that the general settings own. The switch collects personal data: changing it needs what the mail settings
| need (`settings.manage` and a fresh second factor for `mail_settings`). The other switches of the page do not.
*/

it('shows the switch, why an address still cannot be entered, and the invitation period', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get(route('settings.sign-in.edit'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/settings/SignIn')
            ->where('accounts.email_allowed', false)
            ->where('accounts.email_refusal', 'switched_off')
            ->where('accounts.invitation_days', 7));
});

it('switches the address on with a fresh second factor, once, logged with the key and the value', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::MailSettings))
        ->put(route('settings.sign-in.update'), ['mfa_everybody' => false, 'email_allowed' => true])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBeTrue()
        ->and(AuditEntry::query()->where('action', AuditAction::SettingChanged->value)->latest('id')->first()?->context)
        ->toBe(['key' => AccountEmailPolicy::SETTING, 'value' => true]);

    $this->actingAs($operator)->get(route('settings.sign-in.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('accounts.email_allowed', true)->where('mfa.everybody', false));

    // The proof is used up: switching it off again needs a new one.
    $this->from(route('settings.sign-in.edit'))->put(route('settings.sign-in.update'), ['mfa_everybody' => false, 'email_allowed' => false])
        ->assertSessionHasErrors('confirmation');
    expect(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBeTrue();
});

it('leaves the address switch alone when the page sends only the second factor, and the other way round', function () {
    $operator = User::factory()->operator()->create();
    // Another account switched the addresses on while this page was open.
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::user($operator));

    $this->actingAs($operator)->from(route('settings.sign-in.edit'))->put(route('settings.sign-in.update'), ['mfa_everybody' => true])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBeTrue()
        ->and(app(Settings::class)->get(MfaPolicy::SETTING))->toBeTrue();

    $this->withSession(confirmedFor($operator, SecurityAction::MailSettings))
        ->put(route('settings.sign-in.update'), ['email_allowed' => false])->assertSessionHasNoErrors();
    expect(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBeFalse()
        ->and(app(Settings::class)->get(MfaPolicy::SETTING))->toBeTrue();
});

it('refuses to change the address switch without a fresh second factor, and changes nothing else either', function (bool $stored) {
    $operator = User::factory()->operator()->create();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, $stored, Actor::user($operator));
    $before = AuditEntry::query()->count();
    $body = ['mfa_everybody' => true, 'email_allowed' => ! $stored];

    $this->actingAs($operator)->from(route('settings.sign-in.edit'))->put(route('settings.sign-in.update'), $body)
        ->assertRedirect(route('settings.sign-in.edit'))->assertSessionHasErrors('confirmation');
    $this->actingAs($operator)->putJson(route('settings.sign-in.update'), $body)
        ->assertForbidden()->assertJson(['error' => 'confirmation_required', 'action' => 'mail_settings']);
    // A proof for another change does not count.
    $this->actingAs($operator)->withSession(confirmedFor($operator, SecurityAction::PgpKey))
        ->putJson(route('settings.sign-in.update'), $body)->assertForbidden();

    expect(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBe($stored)
        ->and(app(Settings::class)->get(MfaPolicy::SETTING))->toBeNull()
        ->and(AuditEntry::query()->count())->toBe($before);
})->with(['switching on' => false, 'switching off' => true]);

it('refuses to change the address switch without settings.manage, even with a fresh second factor', function () {
    $account = accountWithCustomRole(Permission::LoginMethodsManage);
    $before = AuditEntry::query()->count();

    $this->actingAs($account)->withSession(confirmedFor($account, SecurityAction::MailSettings))
        ->put(route('settings.sign-in.update'), ['mfa_everybody' => true, 'email_allowed' => true])
        ->assertForbidden();

    expect(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBeNull()
        ->and(app(Settings::class)->get(MfaPolicy::SETTING))->toBeNull()
        ->and(AuditEntry::query()->count())->toBe($before);
});

it('keeps the second factor switch where it was: login_methods.manage alone, no confirmation', function () {
    $account = accountWithCustomRole(Permission::LoginMethodsManage);

    // The page always sends the address switch with its stored value; that is no change.
    $this->actingAs($account)->put(route('settings.sign-in.update'), ['mfa_everybody' => true, 'email_allowed' => false])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(app(Settings::class)->get(MfaPolicy::SETTING))->toBeTrue()
        ->and(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBeNull();
});

it('changes nothing about the address when the form does not name it, and logs nothing when the value is the same', function () {
    $operator = User::factory()->operator()->create();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::user($operator));
    $before = AuditEntry::query()->count();

    $this->actingAs($operator)->put(route('settings.sign-in.update'), ['mfa_everybody' => false])->assertRedirect();
    $this->actingAs($operator)->put(route('settings.sign-in.update'), ['mfa_everybody' => false, 'email_allowed' => true])->assertRedirect()->assertSessionHasNoErrors();

    expect(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBeTrue()
        ->and(AuditEntry::query()->count())->toBe($before);
});

it('refuses a switch that is not a boolean and stays out of reach of an account without the right', function () {
    $operator = User::factory()->operator()->create();
    $friend = User::factory()->withRole(Roles::USER)->create();

    $this->actingAs($operator)->put(route('settings.sign-in.update'), ['mfa_everybody' => false, 'email_allowed' => 'maybe'])->assertSessionHasErrors('email_allowed');
    $this->actingAs($friend)->put(route('settings.sign-in.update'), ['mfa_everybody' => false, 'email_allowed' => true])->assertForbidden();

    expect(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBeNull();
});
