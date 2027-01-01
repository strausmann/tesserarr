<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\LoginResolver;
use App\Identity\Rules\Username;
use App\Identity\UsernameDeriver;
use App\Models\User;

/*
| A name can be typed the way Unicode writes it or the way a keyboard gives it: both are one name, written the
| first way wherever it comes in. A name stored before keeps its form and is still found.
*/

/** "Sri Ram" as Tamil keyboards type it, and the same name the way it is stored (U+0BB6 for U+0BB8). */
const SRIRAM_TYPED = "\u{0BB8}\u{0BCD}\u{0BB0}\u{0BC0}\u{0BB0}\u{0BBE}\u{0BAE}\u{0BCD}";
const SRIRAM_STORED = "\u{0BB6}\u{0BCD}\u{0BB0}\u{0BC0}\u{0BB0}\u{0BBE}\u{0BAE}\u{0BCD}";

/** "Anna" in Marathi with the letter and the candra sign apart, and with U+0972 for the two. */
const ANNA_APART = "\u{0905}\u{0945}\u{0928}\u{093E}";
const ANNA_ONE = "\u{0972}\u{0928}\u{093E}";

function signInAs(string $login): ?int
{
    test()->post(route('login.store'), ['login' => $login, 'password' => 'password']);
    $id = auth()->id();
    auth()->logout();
    session()->flush();

    return $id === null ? null : (int) $id;
}

it('takes a common spelling and writes it the preferred way', function (string $typed) {
    $name = Username::normalise($typed);

    expect(Username::accepts($name))->toBeTrue()
        ->and(Username::normalise($name))->toBe($name);
})->with([
    'Tamil Sriram' => [SRIRAM_TYPED],
    'Tamil Sridevi' => ["\u{0BB8}\u{0BCD}\u{0BB0}\u{0BC0}\u{0BA4}\u{0BC7}\u{0BB5}\u{0BBF}"],
    'Marathi Anna' => [ANNA_APART],
    'Marathi Alice' => ["\u{0905}\u{0945}\u{0932}\u{093F}\u{0938}"],
    'Hindi Aakash' => ["\u{0905}\u{093E}\u{0915}\u{093E}\u{0936}"],
    'Arabic Muhammad with its signs' => ["\u{0645}\u{064F}\u{062D}\u{064E}\u{0645}\u{0651}\u{064E}\u{062F}"],
    'Arabic Ali with its signs' => ["\u{0639}\u{064E}\u{0644}\u{0650}\u{064A}\u{0651}"],
    'Arabic with a hamza above alef maksura' => ["\u{0634}\u{0627}\u{0631}\u{0649}\u{0654}"],
    'Persian Maryam' => ["\u{0645}\u{0631}\u{06CC}\u{0645}"],
    'Bengali' => ["\u{09B0}\u{09B9}\u{09BF}\u{09AE}"],
    'Khmer' => ["\u{179F}\u{17BB}\u{1781}\u{17B6}"],
]);

it('signs in with a name typed either way', function () {
    $user = User::factory()->create(['username' => Username::normalise(SRIRAM_TYPED)]);

    expect($user->username)->toBe(SRIRAM_STORED)
        ->and(signInAs(SRIRAM_TYPED))->toBe($user->id)
        ->and(signInAs(SRIRAM_STORED))->toBe($user->id);
});

it('takes the typed spelling for a new name and stores the preferred one', function () {
    $user = User::factory()->create(['username' => 'before']);

    $this->actingAs($user)->patch(route('profile.update'), ['username' => SRIRAM_TYPED, 'display_name' => 'Sri Ram'])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->username)->toBe(SRIRAM_STORED);
});

it('writes a name of a provider the preferred way', function () {
    expect(app(UsernameDeriver::class)->derive(SRIRAM_TYPED))->toBe(SRIRAM_STORED);
});

it('finds an account whose name was stored before in the form it was typed in', function () {
    $user = User::factory()->create(['username' => ANNA_APART]);

    expect(signInAs(ANNA_APART))->toBe($user->id)
        ->and(signInAs('  '.ANNA_APART.' '))->toBe($user->id);
    $this->artisan('tesserarr:user:lock', ['username' => ANNA_APART])->assertSuccessful();
    expect($user->refresh()->locked_at)->not->toBeNull();
});

it('keeps the name of such an account when its profile is saved', function () {
    $user = User::factory()->create(['username' => ANNA_APART]);

    $this->actingAs($user)->patch(route('profile.update'), ['username' => ANNA_APART, 'display_name' => 'Anna'])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->username)->toBe(ANNA_APART);
});

it('never takes one of two such accounts for the other', function () {
    $apart = User::factory()->create(['username' => ANNA_APART]);
    $one = User::factory()->create(['username' => ANNA_ONE]);
    $resolver = app(LoginResolver::class);

    expect($resolver->resolve(ANNA_APART)?->id)->toBe($apart->id)
        ->and($resolver->resolve(ANNA_ONE)?->id)->toBe($one->id);
});

it('takes the other spelling of a stored name for taken', function (string $stored, string $typed) {
    User::factory()->create(['username' => $stored]);
    $user = User::factory()->create(['username' => 'before']);

    $this->actingAs($user)->patch(route('profile.update'), ['username' => $typed, 'display_name' => 'Someone'])
        ->assertSessionHasErrors(['username' => __('validation.unique', ['attribute' => __('validation.attributes.username')])]);
    expect(app(UsernameDeriver::class)->derive($typed))->toBe(Username::normalise($typed).'2');
})->with([
    'stored apart' => [ANNA_APART, ANNA_ONE],
    'stored apart, typed the same way' => [ANNA_APART, ANNA_APART],
    'stored preferred' => [ANNA_ONE, ANNA_APART],
]);

it('says of a spelling with no other form that it looks like another one', function () {
    $name = "\u{1780}\u{1780}\u{1780}\u{17B6}\u{17B7}";

    expect(Username::normalise($name))->toBe($name)
        ->and(validator(['username' => $name], ['username' => [new Username]])->errors()->first('username'))
        ->toBe(__('validation.username.sequence'));
});
