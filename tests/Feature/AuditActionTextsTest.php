<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;

// The log page and the start page word an entry by `audit.action.<action>`; a missing text shows the key to the reader.

it('has a text in English and German for every audit action', function (string $language) {
    $texts = json_decode((string) file_get_contents(base_path("lang/{$language}.json")), true, 512, JSON_THROW_ON_ERROR);

    $missing = collect(AuditAction::cases())
        ->map(fn (AuditAction $action) => 'audit.action.'.$action->value)
        ->reject(fn (string $key) => isset($texts[$key]) && $texts[$key] !== '')
        ->values()->all();

    expect($missing)->toBe([]);
})->with(['en', 'de']);
