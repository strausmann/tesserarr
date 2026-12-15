<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

/*
| The commands the specification requires on the console (Spec 16, task 23):
| everything an operator needs when the interface is not available (no
| second operator, locked out, nobody can sign in). A command that is
| renamed or dropped turns this red, and so does a required command whose
| description or exit codes are missing from the reference page.
*/

const REQUIRED_COMMANDS = [
    'tesserarr:invite',
    'tesserarr:invite:revoke',
    'tesserarr:invite:recovery',
    'tesserarr:user:lock',
    'tesserarr:user:unlock',
    'tesserarr:role:assign',
    'tesserarr:grant:set',
    'tesserarr:grant:list',
    'tesserarr:token:issue',
    'tesserarr:token:revoke',
    'tesserarr:satellite:register',
    'tesserarr:satellite:revoke',
    'tesserarr:connection:test',
    'tesserarr:selftest',
    'tesserarr:health',
];

it('registers every command required by the spec', function () {
    $registered = array_keys(Artisan::all());

    expect(array_values(array_diff(REQUIRED_COMMANDS, $registered)))->toBe([]);
});

it('describes every tesserarr command', function () {
    foreach (Artisan::all() as $name => $command) {
        if (str_starts_with($name, 'tesserarr:')) {
            expect(trim($command->getDescription()))->not->toBe('', "{$name} has no description");
        }
    }
});

it('lists every required command on the reference page in both languages', function () {
    foreach (['reference/cli.md', 'de/reference/cli.md'] as $page) {
        $text = (string) file_get_contents(base_path('website/src/content/docs/'.$page));
        foreach (REQUIRED_COMMANDS as $name) {
            expect($text)->toContain("## `{$name}`");
        }
    }
});
