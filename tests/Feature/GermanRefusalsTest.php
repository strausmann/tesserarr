<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\SecurityAction;
use App\Models\User;
use App\Settings\SettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;

/*
| A refusal is worded in the language of the account, also where it is made early: in the middleware that asks for a
| confirmation, and in a rate limit. The browser here asks for English, so only the account makes it German.
*/

uses(RefreshDatabase::class);

function german(): User
{
    return User::factory()->create(['locale' => 'de']);
}

/** @return array<string, string> */
function askingForEnglish(): array
{
    return ['Accept-Language' => 'en'];
}

it('words a wrong current password in the language of the account', function () {
    $user = german();

    $this->actingAs($user)
        ->withSession(confirmedFor($user, SecurityAction::ChangePassword))
        ->withHeaders(askingForEnglish())
        ->put(route('user-password.update'), [
            'current_password' => 'not the password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
        ->assertSessionHasErrors(['current_password' => 'Das Passwort ist falsch.']);
});

it('words a missing confirmation in the language of the account', function (string $method, string $route) {
    $this->actingAs(german())
        ->withHeaders(askingForEnglish())
        ->call($method, route($route), server: ['HTTP_ACCEPT_LANGUAGE' => 'en'])
        ->assertSessionHasErrors(['confirmation' => __('confirmation.required', [], 'de')]);
})->with([
    'changing the password' => ['PUT', 'user-password.update'],
    'removing the authenticator app' => ['DELETE', 'two-factor.disable'],
]);

it('words the limit on guesses in the language of the account', function () {
    $user = german();
    $guess = fn () => $this->actingAs($user)
        ->withSession(confirmedFor($user, SecurityAction::ChangePassword))
        ->withHeaders(askingForEnglish())
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'not the password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    // Five a minute, twenty an hour: the twenty-first is told by the limit itself.
    for ($minute = 0; $minute < 4; $minute++) {
        for ($try = 0; $try < 5; $try++) {
            $guess();
        }
        $this->travel(61)->seconds();
    }

    $guess()->assertSessionHasErrors(['current_password' => __('Too Many Attempts.', [], 'de')]);
    expect(__('Too Many Attempts.', [], 'de'))->not->toBe('Too Many Attempts.');
});

it('has a German name for every field a rule can refuse', function () {
    $fields = [];
    foreach (SettingKey::cases() as $key) {
        $fields[$key->field()] = 'app/Settings/SettingKey.php';
    }
    // Rules as they are written in this application: 'field' => ['required', …]. Other spellings are not seen.
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Http'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $start = '(?:\[\s*(?:\'(?:required|nullable|sometimes|present|string|integer|boolean|array)(?:[:|][^\']*)?\'\s*[,\]]|Rule::|new [A-Z])|(?:\$\w+\s*\?\s*)?\$this->\w*[Rr]ules\()';
        preg_match_all('/\'([a-z][a-z0-9_.*]*)\'\s*=>\s*'.$start.'/', (string) file_get_contents($file->getPathname()), $found);
        foreach ($found[1] as $field) {
            $fields[$field] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }
    expect($fields)->toHaveKeys(['current_password', 'time_zone', 'code']);

    // The lines as they stand: dots in a key are part of the name, not a path.
    $named = Lang::get('validation.attributes', [], 'de', false);

    expect(array_diff_key($fields, $named))->toBe([]);
});

it('has a German text for every key the application words its answers with', function () {
    $keys = [];
    foreach ([app_path(), base_path('routes'), base_path('bootstrap')] as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/cache/')) {
                continue;
            }
            // Whole literal keys only: a key put together at run time ('a.'.$b) is not one.
            preg_match_all('/(?<![A-Za-z_>])(?:__|trans|trans_choice)\(\s*\'((?:\\\\.|[^\'\\\\])*)\'\s*[,)]/', (string) file_get_contents($file->getPathname()), $found);
            foreach ($found[1] as $key) {
                $keys[stripslashes($key)] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
    }
    expect($keys)->toHaveKey('confirmation.required');

    $missing = array_filter($keys, fn (string $file, string $key) => ! Lang::has($key, 'de', false), ARRAY_FILTER_USE_BOTH);

    expect($missing)->toBe([]);
});
