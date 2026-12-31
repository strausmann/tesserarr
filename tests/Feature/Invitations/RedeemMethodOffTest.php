<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Invitations\Invitation;
use App\Invitations\InvitationService;
use App\Models\User;
use App\Settings\Settings;

/*
| A sign-in method switched off after the link was reserved for it: nothing is used up, and the same link can be
| opened again at once, so that another way can be chosen.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create(['username' => 'alex']);
    $issued = app(InvitationService::class)->issue(Actor::user($this->operator));
    $this->token = $issued->plainToken;
    $this->invitation = (int) $issued->invitation->getKey();
    $this->post('/invite/reserve', ['token' => $this->token])->assertRedirect();
});

/** @return array<string, string> */
function methodOffForm(): array
{
    return ['username' => 'kim', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'];
}

function switchPasswordOff(): void
{
    app(Settings::class)->set('login.password.enabled', false, Actor::cli('test'));
}

/** The link opens again, at once, in this session. */
function assertLinkOpensAgain(): void
{
    $invitation = Invitation::query()->findOrFail(test()->invitation);
    expect($invitation->redeemed_at)->toBeNull()->and($invitation->reserved_until)->toBeNull();
    test()->post('/invite/reserve', ['token' => test()->token])->assertRedirect("/invite/{$invitation->getKey()}");
}

it('gives the reservation back when the password was switched off before it is sent', function () {
    switchPasswordOff();

    $this->post("/invite/{$this->invitation}/password", methodOffForm())
        ->assertRedirect('/invite')
        ->assertSessionHasErrors(['token' => __('invitations.redeem.method_off')]);

    assertLinkOpensAgain();
});

it('gives the reservation back when the method is switched off while the redemption runs', function () {
    User::creating(function (User $user): void {
        if ($user->username === 'kim') {
            switchPasswordOff();
        }
    });

    $this->post("/invite/{$this->invitation}/password", methodOffForm())
        ->assertRedirect('/invite')
        ->assertSessionHasErrors(['token' => __('invitations.redeem.method_off')]);

    expect(User::query()->where('username', 'kim')->exists())->toBeFalse();
    assertLinkOpensAgain();
});

it('gives the reservation back when passkeys were switched off before they are asked for', function () {
    app(Settings::class)->set('login.passkey.enabled', false, Actor::cli('test'));

    $this->getJson("/invite/{$this->invitation}/passkey/options?username=kim")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['token' => __('invitations.redeem.method_off')]);

    assertLinkOpensAgain();
});
