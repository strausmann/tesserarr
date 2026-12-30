<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\ConfirmationProof;
use App\Mfa\ProofKind;
use App\Mfa\SecurityAction;
use Carbon\CarbonImmutable;

it('holds only between its issue time and its end', function (int $offset, bool $valid) {
    $issued = CarbonImmutable::parse('2026-12-01 12:00:00');
    $action = SecurityAction::cases()[0];
    $proof = new ConfirmationProof(ProofKind::cases()[0], 7, $action, $issued, 'nonce');

    expect($proof->isValidFor(7, $action, $issued->addSeconds($offset)))->toBe($valid);
})->with([
    'a second before it was issued' => [-1, false],
    'an hour before it was issued' => [-3600, false],
    'at the second of issue' => [0, true],
    'just before the end' => [ConfirmationProof::TTL_SECONDS - 1, true],
    'at the end' => [ConfirmationProof::TTL_SECONDS, false],
]);
