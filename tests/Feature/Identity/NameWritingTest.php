<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Roles;
use App\Identity\Header\HeaderSignIn;
use App\Identity\NameForm;
use App\Identity\Rules\DisplayName;
use App\Identity\Rules\Username;
use App\Identity\UsernameDeriver;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

// What a writing needs stays in a display name; a username stays strict (NameFormTest has the other side).

it('keeps the invisible characters that a writing needs in a display name', function (string $name) {
    expect(Validator::make(['display_name' => $name], ['display_name' => [new DisplayName]])->errors()->all())->toBe([])
        ->and(HeaderSignIn::usableName($name))->toBe($name);
})->with([
    'a heart with its emoji selector' => ["Ada \u{2764}\u{FE0F}"],
    'a family joined by zero-width joiners' => ["Ada \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"],
    'a joined emoji with a skin tone and a selector' => ["Ada \u{1F469}\u{1F3FD}\u{200D}\u{2695}\u{FE0F}"],
    'a flag made with a joiner' => ["Ada \u{1F3F3}\u{FE0F}\u{200D}\u{1F308}"],
    'a keycap' => ["Ada 1\u{FE0F}\u{20E3}"],
    'Persian with a non-joiner' => ["\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}"],
    'a joiner after a virama' => ["\u{0915}\u{094D}\u{200D}\u{0937}"],
    'a non-joiner after a virama' => ["\u{0915}\u{094D}\u{200C}\u{0937}"],
]);

it('refuses a joiner or selector that the writing does not need, and says so', function (string $name, string $cleaned) {
    expect(Validator::make(['display_name' => $name], ['display_name' => [new DisplayName]])->errors()->all())
        ->toBe([__('validation.display_name.format', ['attribute' => 'display name'])])
        ->and(HeaderSignIn::usableName($name))->toBe($cleaned);
})->with([
    'a joiner between Latin letters' => ["A\u{200D}da", 'Ada'],
    'a non-joiner between Latin letters' => ["A\u{200C}da", 'Ada'],
    'a joiner behind an emoji with nothing after it' => ["Ada \u{1F468}\u{200D}", "Ada \u{1F468}"],
    'two selectors on a heart' => ["Ada \u{2764}\u{FE0F}\u{FE0F}", "Ada \u{2764}\u{FE0F}"],
    'two non-joiners in Persian' => ["\u{0645}\u{06CC}\u{200C}\u{200C}\u{062E}", "\u{0645}\u{06CC}\u{062E}"],
    'a selector on a letter' => ["A\u{FE0F}da", 'Ada'],
]);

it('names the length, not the characters, for a display name that is too long', function (string $language) {
    app()->setLocale($language);

    $errors = Validator::make(['display_name' => str_repeat('a', 256)], ['display_name' => [new DisplayName]])->errors();

    expect($errors->first('display_name'))->toBe(__('validation.display_name.length', ['max' => 255]))
        ->and($errors->first('display_name'))->not->toBe('validation.display_name.length');
})->with(['en', 'de']);

it('keeps emoji and joiners out of a username', function (string $name) {
    expect(Validator::make(['username' => $name], ['username' => [new Username]])->passes())->toBeFalse();
})->with([
    'a heart' => ["ada\u{2764}\u{FE0F}"],
    'Persian with a non-joiner' => ["\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}"],
]);

it('refuses a new username with a mark of another writing and takes it out of a derived one', function () {
    $passes = fn (string $name): bool => Validator::make(['username' => $name], ['username' => [new Username]])->passes();

    expect($passes("ali\u{0E34}ce"))->toBeFalse()
        ->and($passes("ali\u{064E}ce"))->toBeFalse()
        ->and($passes("\u{0628}\u{064E}\u{0628}\u{064E}"))->toBeTrue()
        ->and($passes("q\u{0301}a"))->toBeTrue()
        ->and($passes("\u{0915}\u{0941}\u{0930}\u{0923}"))->toBeTrue()
        ->and(app(UsernameDeriver::class)->derive("ali\u{0E34}ce@idp.test"))->toBe('alice');
});

it('takes a name that differs by accents alone for an existing username', function (string $existing, string $new) {
    User::factory()->create(['username' => $existing]);
    $bob = User::factory()->withRole(Roles::USER)->create(['username' => 'bob']);

    $this->actingAs($bob)->patch('/settings/profile', ['username' => $new, 'display_name' => 'Bob'])
        ->assertSessionHasErrors(['username' => __('validation.unique', ['attribute' => 'username'])]);
})->with([
    'a dot above' => ['alice', "alic\u{0117}"],
    'a dot below' => ['alice', "al\u{1ECB}ce"],
    'an acute accent' => ['jose', "jos\u{00E9}"],
    'an accented name already there' => ["jos\u{00E9}", 'Jose'],
]);

it('lets an accent show in the display name, and lets accounts that have such usernames be saved', function () {
    User::factory()->create(['username' => 'jose']);
    $old = User::factory()->withRole(Roles::USER)->create(['username' => "jos\u{00E9}"]);
    $mixed = User::factory()->withRole(Roles::USER)->create(['username' => "ali\u{0E34}ce"]);

    $this->actingAs($old)->patch('/settings/profile', ['username' => "jos\u{00E9}", 'display_name' => "Jos\u{00E9}"])->assertSessionHasNoErrors();
    $this->actingAs($mixed)->patch('/settings/profile', ['username' => "ali\u{0E34}ce", 'display_name' => 'A'])->assertSessionHasNoErrors();
});

it('takes foreign marks out of a very long name in one pass', function () {
    $long = str_repeat("a\u{0E34}", 5_000);
    $started = hrtime(true);

    $left = NameForm::withoutForeignMarks($long);

    // One pass takes some milliseconds; a pass per character takes far longer than the limit at this length.
    expect($left)->toBe(str_repeat('a', 5_000))
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(3.0);
});

it('derives a composed username where a removed character stood between a letter and its mark', function (string $between) {
    $derived = app(UsernameDeriver::class)->derive("e{$between}\u{0301}ric@idp.test");

    expect($derived)->toBe("\u{00E9}ric")
        ->and(Validator::make(['username' => $derived], ['username' => [new Username]])->passes())->toBeTrue();
})->with([
    'a mark of another writing' => ["\u{0E34}"],
    'a character no username has' => ['!'],
]);
