<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Identity\LoginMethod;
use App\Identity\Oidc\OidcFlow;
use App\Identity\Plex\PlexPinFlow;
use App\Mfa\FactorReset;

/*
| A German message never shows a field by its key, and never a value by its key: every field a rule in app/ names
| has a name in lang/de/validation.php, and every value a message can name (`required_if` and the like) has one
| under `values`.
*/

/** @return array<string, string> file path to source */
function appSources(): array
{
    $sources = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/app', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() === 'php') {
            $sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }
    }

    return $sources;
}

/** @return array<string, mixed> */
function germanRules(): array
{
    return require dirname(__DIR__, 3).'/lang/de/validation.php';
}

it('names every field a rule checks', function () {
    $fields = [];
    foreach (appSources() as $source) {
        preg_match_all('/\'([a-z_]+(?:\.(?:\*|[a-z_]+))*)\'\s*=>\s*\[\s*\'(?:required|sometimes|nullable|present|bail|accepted|prohibited|string|integer|array|boolean|file)[a-z_]*(?::|\'(?!\s*=>))/', $source, $found);
        array_push($fields, ...$found[1]);
    }
    $missing = array_values(array_diff(array_unique($fields), array_keys(germanRules()['attributes'])));

    expect(count(array_unique($fields)))->toBeGreaterThan(80)
        ->and($fields)->toContain('save_anyway', 'jmap_username', 'rows.*.plex_path')
        ->and($missing)->toBe([]);
});

it('names every value a conditional rule can put into a message', function () {
    // The values of each field a conditional rule looks at.
    $known = [
        'audience' => ['all', 'user'],
        'factor' => FactorReset::FACTORS,
        'intent' => [OidcFlow::SIGN_IN, OidcFlow::REDEEM, PlexPinFlow::SIGN_IN, PlexPinFlow::REDEEM],
        'method' => ['token', 'password', LoginMethod::Oidc->value, LoginMethod::Plex->value, LoginMethod::Header->value],
    ];
    $conditions = [];
    foreach (appSources() as $source) {
        preg_match_all('/\b(?:required|prohibited|missing|present|accepted|declined|exclude)_(?:if|unless):([a-z_]+)/', $source, $found);
        array_push($conditions, ...$found[1]);
    }
    $values = germanRules()['values'];

    expect($conditions)->not->toBeEmpty()
        // A new conditional rule lists the values of its field above.
        ->and(array_values(array_diff(array_unique($conditions), array_keys($known))))->toBe([]);
    foreach ($known as $field => $list) {
        expect(array_values(array_diff($list, array_keys($values[$field] ?? []))))->toBe([], $field);
    }
});
