<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Issue 288 review (M1, N5): Fortify's store looks the account up by the column `login`, which this app's users table
// does not have, so the route answered 500 for every call, and it was a guess target next to the confirmation of
// ConfirmationProof (which has replaced the confirmation of the whole session). Nothing in the interface sends to it,
// so its page is gone as well.
test('the session-wide password confirmation is switched off: no guess target, no server error', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/user/confirm-password', ['password' => 'password'])
        ->assertNotFound();
});

test('the switched-off confirmation asks a guest to sign in, as before', function () {
    $this->post('/user/confirm-password', ['password' => 'password'])
        ->assertRedirect(route('login'));
});

// Nothing in the interface or in the packages calls them (the passkey confirmation was reached only from that page).
test('the routes only the session-wide confirmation used are gone', function (string $method, string $uri) {
    $user = User::factory()->create();

    $this->actingAs($user)->call($method, $uri)->assertNotFound();
})->with([
    ['GET', '/user/confirmed-password-status'],
    ['GET', '/passkeys/confirm/options'],
    ['POST', '/passkeys/confirm'],
]);

test('there is no page for it any more: a signed-in person who opens the address gets no form', function () {
    $user = User::factory()->create();

    // The route that is left takes POST only: opening the address answers 405, and no Inertia page is rendered.
    $this->actingAs($user)->get('/user/confirm-password')->assertStatus(405);
});
