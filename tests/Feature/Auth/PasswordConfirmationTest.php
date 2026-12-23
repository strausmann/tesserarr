<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('confirm password screen can be rendered', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('password.confirm'));

    $response->assertOk();

    $response->assertInertia(fn (Assert $page) => $page
        ->component('auth/ConfirmPassword'),
    );
});

test('password confirmation requires authentication', function () {
    $response = $this->get(route('password.confirm'));

    $response->assertRedirect(route('login'));
});

// Issue 288 review (M1): Fortify's store looks the account up by the column `login`, which this app's users table
// does not have, so the route answered 500 for every call, and it was a guess target next to the confirmation of
// ConfirmationProof (which has replaced the confirmation of the whole session). Nothing in the interface sends to it.
test('the session-wide password confirmation is switched off: no guess target, no server error', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('password.confirm.store'), ['password' => 'password'])
        ->assertNotFound();
});

test('the switched-off confirmation asks a guest to sign in, as before', function () {
    $this->post(route('password.confirm.store'), ['password' => 'password'])
        ->assertRedirect(route('login'));
});
