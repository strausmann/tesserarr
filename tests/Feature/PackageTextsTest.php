<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Support\Facades\Lang;

/*
| Sign-in packages answer people with their own `__()` texts. Each needs a
| German translation in this project; a package update that adds a text fails
| here.
*/

/** Fortify's password rule is not used (the app validates with the framework's), so its texts are never shown. */
const UNUSED_PACKAGE_FILE = 'laravel/fortify/src/Rules/Password.php';

/** @return array<string, string> translation key => the file that uses it */
function packageTexts(): array
{
    $texts = [];
    foreach (['fortify', 'passkeys', 'sanctum'] as $package) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path("vendor/laravel/{$package}/src"), FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = str_replace(base_path('vendor').'/', '', $file->getPathname());
            if ($path === UNUSED_PACKAGE_FILE) {
                continue;
            }
            preg_match_all('/(?<![A-Za-z_>])(?:__|trans)\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/', (string) file_get_contents($file->getPathname()), $found);
            foreach ($found[2] as $text) {
                $texts[stripslashes($text)] = $path;
            }
        }
    }

    return $texts;
}

it('has a German text for every text of the sign-in packages', function () {
    $texts = packageTexts();
    expect($texts)->toHaveKey('Passkey not recognized. It may have been removed from your account.');

    $missing = array_filter($texts, fn (string $file, string $key) => ! Lang::has($key, 'de', false), ARRAY_FILTER_USE_BOTH);

    expect($missing)->toBe([]);
});

it('has a German text for every status the password broker answers with', function () {
    // Fortify translates these through a variable, so the scan above cannot see them.
    foreach (['reset', 'sent', 'throttled', 'token', 'user'] as $status) {
        expect(Lang::has("passwords.{$status}", 'de', false))->toBeTrue($status);
    }
});

it('does not use the package file it leaves out', function () {
    $uses = shell_exec('grep -rlF '.escapeshellarg('Laravel\\Fortify\\Rules').' '.escapeshellarg(app_path()));

    expect(trim((string) $uses))->toBe('');
});
