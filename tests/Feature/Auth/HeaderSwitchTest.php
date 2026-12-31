<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Identity\Identity;
use App\Invitations\Invitation;
use App\Invitations\InvitationService;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The entry of a forward-auth proxy (`GET /auth/header`) reached with a session that is signed in as somebody else.
| Any page of any site can send a browser there, so a GET never changes the account: the person confirms it with a
| form of the instance (`POST /auth/header/switch`, with its forgery protection).
*/

beforeEach(function () {
    config(['app.url' => 'https://tesserarr.example.org']);
    enableHeaderAuth();
});

/** The confirmation as the form of the page sends it: through the proxy, like the entry. */
function headerSwitch(array $headers = []): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->withHeaders([
        'X-Tesserarr-Header-Auth' => HEADER_TEST_SECRET,
        'Remote-User-Id' => 'portal-user-1',
        ...$headers,
    ])->post(route('header.switch'));
}

it('asks before it changes the signed-in account, and changes nothing by itself', function () {
    $other = headerAccount('portal-user-1');
    $current = User::factory()->create(['display_name' => 'Bob Example']);
    $this->actingAs($current);

    headerEntry()->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/HeaderSwitch')
        ->where('current', 'Bob Example')
        ->where('portal', 'Alice Example'));

    $this->assertAuthenticatedAs($current);
    expect($other->fresh()?->display_name)->not->toBe('Alice Example');
});

it('changes the account once it is confirmed, without what the session held before', function () {
    $other = headerAccount('portal-user-1');
    $this->actingAs(User::factory()->create())->withSession(['of_the_first_account' => 'kept?']);

    headerSwitch()->assertRedirect(route('home'))->assertSessionMissing('of_the_first_account');

    $this->assertAuthenticatedAs($other);
});

it('signs the same account in again without asking', function () {
    $user = headerAccount('portal-user-1');
    $this->actingAs($user);

    headerEntry()->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
});

it('keeps the account when the portal names nobody with an account', function () {
    $current = User::factory()->create();
    $this->actingAs($current);

    headerEntry()->assertRedirect(route('login'));

    $this->assertAuthenticatedAs($current);
});

it('keeps the account when the switch is refused', function () {
    headerAccount('portal-user-1')->forceFill(['locked_at' => now()])->save();
    $current = User::factory()->create();
    $this->actingAs($current);

    headerSwitch()->assertRedirect(route('login'));

    $this->assertAuthenticatedAs($current);
});

it('switches only for a request that may speak for the portal', function () {
    headerAccount('portal-user-1');
    $current = User::factory()->create();
    $this->actingAs($current);

    headerSwitch(['X-Tesserarr-Header-Auth' => 'not-the-secret-not-the-secret-32'])->assertRedirect(route('login'));

    $this->assertAuthenticatedAs($current);
});

it('switches nobody in who is not signed in', function () {
    headerAccount('portal-user-1');

    headerSwitch()->assertRedirect(route('login'));

    $this->assertGuest();
});

it('asks before an invitation makes another account next to a signed-in one, and uses it on confirmation', function () {
    $issued = app(InvitationService::class)->issue(Actor::cli('test'));
    $current = User::factory()->create();
    $this->actingAs($current);
    $this->post(route('header.invitation'), ['token' => $issued->plainToken])->assertRedirect(route('header.enter'));

    headerEntry(['Remote-Name' => 'New Person'])->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/HeaderSwitch'));
    $this->assertAuthenticatedAs($current);
    expect(Invitation::query()->findOrFail($issued->invitation->getKey())->redeemed_at)->toBeNull();

    headerSwitch(['Remote-Name' => 'New Person'])->assertRedirect(route('home'));

    $user = User::query()->where('display_name', 'New Person')->firstOrFail();
    $this->assertAuthenticatedAs($user);
    expect(Identity::query()->where('user_id', $user->id)->count())->toBe(1);
});
