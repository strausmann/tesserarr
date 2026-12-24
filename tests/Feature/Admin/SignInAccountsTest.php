<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Roles;
use App\Models\User;
use App\Privacy\AccountEmailPolicy;
use App\Settings\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/*
| "Konten und Einladungen" of the sign-in settings (P14, Settings-Auth.dc.html): the switch for the address of an
| account is the setting `email.allowed`; the page says what else keeps an address out, and shows the invitation
| period that the general settings own.
*/

it('shows the switch, why an address still cannot be entered, and the invitation period', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get(route('settings.sign-in.edit'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/settings/SignIn')
            ->where('accounts.email_allowed', false)
            ->where('accounts.email_refusal', 'switched_off')
            ->where('accounts.invitation_days', 7));
});

it('switches the address on, logged with the key and the value, and leaves the second factor alone', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->put(route('settings.sign-in.update'), ['mfa_everybody' => false, 'email_allowed' => true])->assertRedirect();

    expect(app(Settings::class)->get(AccountEmailPolicy::SETTING))->toBeTrue()
        ->and(AuditEntry::query()->where('action', AuditAction::SettingChanged->value)->latest('id')->first()?->context)
        ->toBe(['key' => AccountEmailPolicy::SETTING, 'value' => true]);

    $this->actingAs($operator)->get(route('settings.sign-in.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('accounts.email_allowed', true)->where('mfa.everybody', false));
});

it('changes nothing about the address when the form does not name it, and logs nothing when the value is the same', function () {
    $operator = User::factory()->operator()->create();
    app(Settings::class)->set(AccountEmailPolicy::SETTING, true, Actor::user($operator));
    $before = AuditEntry::query()->count();

    $this->actingAs($operator)->put(route('settings.sign-in.update'), ['mfa_everybody' => false])->assertRedirect();
    $this->actingAs($operator)->put(route('settings.sign-in.update'), ['mfa_everybody' => false, 'email_allowed' => true])->assertRedirect();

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
