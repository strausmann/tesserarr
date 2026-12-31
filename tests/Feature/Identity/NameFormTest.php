<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Authorization\Roles;
use App\Identity\Header\HeaderSignIn;
use App\Identity\IdentityClaim;
use App\Identity\LoginMethod;
use App\Identity\NameForm;
use App\Identity\Rules\DisplayName;
use App\Identity\Rules\UnlikeOtherUsernames;
use App\Identity\Rules\Username;
use App\Identity\UsernameDeriver;
use App\Invitations\FirstFactor;
use App\Invitations\InvitationService;
use App\Invitations\UsernameTaken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

// Names that look like other names: characters nobody sees (some of them count as letters), and confusables.

dataset('invisible', [
    'Hangul filler U+3164' => ["\u{3164}"],
    'Hangul choseong filler U+115F' => ["\u{115F}"],
    'Hangul jungseong filler U+1160' => ["\u{1160}"],
    'halfwidth filler U+FFA0' => ["\u{FFA0}"],
    'combining grapheme joiner U+034F' => ["\u{034F}"],
    'variation selector U+FE0F' => ["\u{FE0F}"],
    'zero width space U+200B' => ["\u{200B}"],
    'line separator U+2028' => ["\u{2028}"],
    'paragraph separator U+2029' => ["\u{2029}"],
    'empty Braille pattern U+2800' => ["\u{2800}"],
    'Egyptian full blank U+13441' => ["\u{13441}"],
    'Egyptian half blank U+13442' => ["\u{13442}"],
    'Khitan filler U+16FE4' => ["\u{16FE4}"],
    'null notehead U+1D159' => ["\u{1D159}"],
]);

it('refuses a character nobody sees in a username and in a display name', function (string $hidden) {
    $errors = fn (string $field, object $rule, string $value) => Validator::make([$field => $value], [$field => [$rule]])->errors()->get($field);

    expect($errors('username', new Username, "ali{$hidden}ce"))->not->toBe([])
        ->and($errors('display_name', new DisplayName, "Ali{$hidden}ce"))->not->toBe([]);
})->with('invisible');

it('removes it from a name a provider sends', function (string $hidden) {
    expect(app(UsernameDeriver::class)->derive("ca{$hidden}rol@idp.test"))->toBe('carol')
        ->and(HeaderSignIn::usableName("Car{$hidden}ol"))->toBeIn([null, 'Carol'])
        ->and(HeaderSignIn::usableName($hidden))->toBeNull();

    $operator = User::factory()->operator()->create(['username' => 'alex']);
    $issued = app(InvitationService::class)->issue(Actor::user($operator));
    $user = app(InvitationService::class)->redeem($issued->plainToken, new IdentityClaim(LoginMethod::Oidc, 'example', 'sub-1', "ki{$hidden}m", null, "Ki{$hidden}m"), '192.0.2.2')->user;

    expect($user->username)->toBe('kim')->and($user->display_name)->toBe('Kim');
})->with('invisible');

it('puts a letter and its mark together again after taking out what stood between', function () {
    $derived = app(UsernameDeriver::class)->derive("a\u{034F}\u{0308}bc@idp.test");

    expect($derived)->toBe("\u{00E4}bc")
        ->and(Validator::make(['username' => $derived], ['username' => [new Username]])->passes())->toBeTrue()
        ->and(HeaderSignIn::usableName("A\u{034F}\u{0308}da"))->toBe("\u{00C4}da");
});

it('refuses a new username that can be taken for an existing one, with the words of a taken name', function (string $name) {
    User::factory()->create(['username' => 'alice']);
    $bob = User::factory()->withRole(Roles::USER)->create(['username' => 'bob']);
    $taken = __('validation.unique', ['attribute' => 'username']);

    $this->actingAs($bob)->patch('/settings/profile', ['username' => $name, 'display_name' => 'Bob'])
        ->assertSessionHasErrors(['username' => $taken]);

    expect($bob->fresh()?->username)->toBe('bob');
})->with([
    'the same name' => ['alice'],
    'a digit for a letter' => ['a1ice'],
    'a Cyrillic letter' => ["\u{0430}lice"],
]);

it('derives a numbered name from a provider when the plain one looks like another', function () {
    User::factory()->create(['username' => 'alice']);

    $derived = app(UsernameDeriver::class)->derive("\u{0430}lice@idp.test");

    expect($derived)->not->toBe("\u{0430}lice")->and($derived)->toBe("\u{0430}lice2");
});

it('refuses a chosen name that looks like another at the end of a redemption', function () {
    $operator = User::factory()->operator()->create(['username' => 'alex']);
    User::factory()->create(['username' => 'alice']);
    $service = app(InvitationService::class);
    $reservation = $service->reserve($service->issue(Actor::user($operator))->plainToken, '192.0.2.1');
    $claim = new IdentityClaim(LoginMethod::Password, 'local', (string) $reservation->accountId, username: 'a1ice', displayName: 'a1ice', usernameChosen: true);

    expect(fn () => $service->complete($reservation, $claim, FirstFactor::password('a-long-password-1'), '192.0.2.1'))
        ->toThrow(UsernameTaken::class)
        ->and(User::query()->where('username', 'a1ice')->exists())->toBeFalse();
});

it('refuses it already when the redemption form is sent', function () {
    $operator = User::factory()->operator()->create(['username' => 'alex']);
    User::factory()->create(['username' => 'alice']);
    $issued = app(InvitationService::class)->issue(Actor::user($operator));
    $this->post('/invite/reserve', ['token' => $issued->plainToken])->assertRedirect();
    $id = $issued->invitation->getKey();

    $this->from("/invite/{$id}")->post("/invite/{$id}/password", [
        'username' => 'A1ice', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1',
    ])->assertSessionHasErrors(['username' => __('validation.unique', ['attribute' => 'username'])]);
});

it('leaves an account that already has such a name as it is, and lets it be saved', function () {
    User::factory()->create(['username' => 'alice']);
    $old = User::factory()->withRole(Roles::USER)->create(['username' => "ali\u{3164}ce", 'display_name' => "A\u{034F}B"]);

    $this->actingAs($old)->patch('/settings/profile', ['username' => "ali\u{3164}ce", 'display_name' => "A\u{034F}B"])
        ->assertSessionHasNoErrors();
    $this->artisan('tesserarr:role:assign', ['username' => "ali\u{3164}ce", 'role' => 'user'])->assertSuccessful();

    expect($old->fresh()?->username)->toBe("ali\u{3164}ce");
});

it('refuses such a name for a role', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->post('/roles', ['name' => "Gue\u{3164}sts", 'permissions' => []])
        ->assertSessionHasErrors('name');
});

it('compares plain names as ICU does', function () {
    $checker = new Spoofchecker;
    $chars = str_split('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._- ');
    $pairs = [];
    foreach ($chars as $a) {
        foreach ($chars as $b) {
            $pairs[] = [$a, $b];
            // Two characters that look like one ("rn" and "m", "vv" and "w" ...).
            foreach (['m', 'w', 'd', 'l', 'O'] as $one) {
                $pairs[] = [$a.$b, $one];
            }
        }
    }
    $skeleton = new ReflectionMethod(NameForm::class, 'skeleton');
    $differ = [];
    foreach ($pairs as [$a, $b]) {
        if (($a === $b || $checker->areConfusable($a, $b)) !== ($skeleton->invoke(null, $a) === $skeleton->invoke(null, $b))) {
            $differ[] = $a.' / '.$b;
        }
    }

    expect($differ)->toBe([]);
});

it('compares nothing for a name the format refuses', function (string $name) {
    User::factory()->create(['username' => 'alice']);
    DB::enableQueryLog();

    Validator::make(['username' => $name], ['username' => [new UnlikeOtherUsernames]])->passes();

    expect(DB::getQueryLog())->toBe([]);
})->with([
    'too long' => [str_repeat('a', 100_000)],
    'no UTF-8' => ["ali\xC3ce"],
]);
