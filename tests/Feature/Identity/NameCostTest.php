<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\DoNotEmit;
use App\Identity\Header\HeaderSignIn;
use App\Identity\NameForm;
use App\Identity\Rules\DisplayName;
use App\Identity\Rules\Username;
use App\Identity\UsernameDeriver;
use App\Models\User;
use App\Privacy\EmailNormalizer;

/*
| What a name costs grows with its length, not with its square, and nothing longer than a name is shaped at all:
| a request can carry megabytes.
*/

/** The shortest of three runs, in nanoseconds. */
function fastest(Closure $run): int
{
    $times = [];
    for ($i = 0; $i < 3; $i++) {
        $start = hrtime(true);
        $run();
        $times[] = hrtime(true) - $start;
    }

    return min($times);
}

it('looks at a long run of tags, joiners or marks about as fast as at other invisible characters', function (string $long) {
    $plain = str_repeat("\u{200B}", mb_strlen($long));

    // Looked at once each, a run costs about what another does; looked through from every position, thousands of
    // times as much.
    expect(fastest(fn () => NameForm::hasHidden($long)))->toBeLessThan(20 * fastest(fn () => NameForm::hasHidden($plain)) + 20_000_000);
})->with([
    'tags behind a flag' => fn () => "\u{1F3F4}".str_repeat("\u{E0061}", 4000),
    'black flags and tags' => fn () => str_repeat("\u{1F3F4}\u{E0061}", 4000),
    'non-joiners between marks' => fn () => "\u{0628}".str_repeat("\u{064B}\u{200C}", 4000),
    'one long run of marks' => fn () => "\u{0628}\u{200C}".str_repeat("\u{064B}", 8000),
    'selectors' => fn () => str_repeat("\u{FE0F}", 8000),
    'joiners' => fn () => str_repeat("\u{200D}", 8000),
]);

it('refuses a long display name by its length, before it looks at its characters', function () {
    $validator = validator(['name' => str_repeat("\u{E0061}", 256)], ['name' => [new DisplayName]]);

    expect($validator->errors()->get('name'))->toBe([__('validation.display_name.length', ['attribute' => 'name', 'max' => 255])]);
});

it('does not normalise a text far longer than what it could be', function () {
    $long = str_repeat("e\u{0301}", 3000);

    expect(Username::normalise($long))->toBe($long)
        ->and(NameForm::normalised($long))->toBe($long)
        ->and(EmailNormalizer::normalize($long.'@example.invalid'))->toStartWith($long)
        ->and(Username::normalise("e\u{0301}va"))->toBe('éva');
});

it('does not rewrite a chain of sequences far longer than a username', function () {
    // Every pass of the rewrite frees the next pair: one pass for each of them.
    $chain = "\u{0916}".str_repeat("\u{094D}\u{093E}", 680);

    expect(Username::normalise($chain))->toBe($chain)
        ->and(DoNotEmit::preferred($chain))->toBe($chain)
        ->and(Username::normalise("\u{0916}".str_repeat("\u{094D}\u{093E}", 3)))->toBe("\u{0916}");
});

it('looks at no more of a name from a provider or a header than a name can come from', function () {
    expect(app(UsernameDeriver::class)->derive(str_repeat('.', 600).'sam'))->toBe('user')
        ->and(HeaderSignIn::usableName(str_repeat("\u{FE0F}", 400).'Sam'))->toBeNull();
});

it('saves no long name through the profile', function () {
    $user = User::factory()->create(['username' => 'kim']);

    $this->actingAs($user)->patch(route('profile.update'), ['username' => 'kim', 'display_name' => "\u{1F3F4}".str_repeat("\u{E0061}", 5000)])
        ->assertSessionHasErrors(['display_name' => __('validation.display_name.length', ['attribute' => __('validation.attributes.display_name'), 'max' => 255])]);
});
