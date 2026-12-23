<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;

/*
| The audit log and "My activity" show every action as text ("Token issued"), looked up as
| `audit.action.<value>`. An action without a text shows the raw key to the reader (issue #282),
| so an action added to AuditAction without its English and German text fails here.
*/

/** @return array<string, string> */
function auditLangFile(string $language): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../../../lang/'.$language.'.json'), true, 512, JSON_THROW_ON_ERROR);
}

it('has a text in English and German for every audit action', function (string $language) {
    $texts = auditLangFile($language);
    $missing = [];

    foreach (AuditAction::cases() as $action) {
        $key = 'audit.action.'.$action->value;
        if (! isset($texts[$key]) || trim($texts[$key]) === '') {
            $missing[] = $key;
        }
    }

    expect($missing)->toBe([]);
})->with(['en', 'de']);

it('has no audit text for an action that does not exist', function (string $language) {
    $known = array_map(static fn (AuditAction $a): string => 'audit.action.'.$a->value, AuditAction::cases());
    $extra = array_values(array_filter(
        array_keys(auditLangFile($language)),
        static fn (string $key): bool => str_starts_with($key, 'audit.action.') && ! in_array($key, $known, true),
    ));

    expect($extra)->toBe([]);
})->with(['en', 'de']);
