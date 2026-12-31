<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Mail\WithoutKeyPolicy;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Mail held back after a restore (ADR-0034): the owner and the operator can see
| it, and the owner can choose to go on without a key.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->user = User::factory()->create();
    DB::table('users')->where('id', $this->user->id)->update(['mail_held_at' => now()]);
    $this->user->refresh();
});

function releases(): int
{
    return AuditEntry::query()->where('action', AuditAction::PgpHoldReleased->value)->count();
}

it('tells the owner that mail is held back, and whether mail without a key is sent at all', function (WithoutKeyPolicy $policy, bool $withheld) {
    app(Settings::class)->set(WithoutKeyPolicy::SETTING, $policy->value, Actor::console());

    $this->actingAs($this->user)->get('/account')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold.withheld', $withheld));

    DB::table('users')->where('id', $this->user->id)->update(['mail_held_at' => null]);
    $this->actingAs($this->user->refresh())->get('/account')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHold', null));
})->with([[WithoutKeyPolicy::SendPlain, false], [WithoutKeyPolicy::Withhold, true]]);

it('lets the owner go on without a key, after a fresh confirmation', function () {
    $this->actingAs($this->user)->delete('/account/pgp-key/hold');
    expect(WithoutKeyPolicy::heldBack($this->user->id))->toBeTrue()->and(releases())->toBe(0);

    $this->actingAs($this->user)->withSession(confirmedFor($this->user, SecurityAction::PgpKey))
        ->delete('/account/pgp-key/hold')->assertRedirect();

    expect(WithoutKeyPolicy::heldBack($this->user->id))->toBeFalse()->and(releases())->toBe(1);

    // Nothing held, nothing to release or to log.
    $this->actingAs($this->user->refresh())->withSession(confirmedFor($this->user, SecurityAction::PgpKey))
        ->delete('/account/pgp-key/hold')->assertRedirect();
    expect(releases())->toBe(1);
});

it('shows the operator that mail to an account is held back', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get('/users/'.$this->user->id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHeld', true));
    $this->actingAs($operator)->get('/users/'.$operator->id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mailHeld', false));
});
