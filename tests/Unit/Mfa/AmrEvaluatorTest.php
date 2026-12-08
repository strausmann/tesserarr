<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mfa\AmrEvaluator;
use App\Mfa\MfaEvidence;
use Carbon\CarbonImmutable;

/*
| What the ID token of this sign-in says about a second factor (Spec 9.3):
| only `amr` and `auth_time` of the token count. `mfa`, or one knowledge and
| one possession factor, prove it; a missing or malformed `amr` proves
| nothing; an `auth_time` older than max_age (plus 60 s leeway) is stale.
*/

$now = CarbonImmutable::create(2026, 12, 3, 12, 0, 0, 'UTC');

it('evaluates amr and auth_time of an id token', function (array $claims, MfaEvidence $expected) use ($now) {
    expect(app(AmrEvaluator::class)->evaluate($claims, 300, $now))->toBe($expected);
})->with([
    'mfa' => [['amr' => ['mfa'], 'auth_time' => $now->getTimestamp() - 10], MfaEvidence::Proven],
    'pwd and otp' => [['amr' => ['pwd', 'otp'], 'auth_time' => $now->getTimestamp() - 10], MfaEvidence::Proven],
    'pin and hwk' => [['amr' => ['pin', 'hwk'], 'auth_time' => $now->getTimestamp()], MfaEvidence::Proven],
    'kba and totp' => [['amr' => ['kba', 'totp'], 'auth_time' => $now->getTimestamp()], MfaEvidence::Proven],
    'pwd only' => [['amr' => ['pwd'], 'auth_time' => $now->getTimestamp() - 10], MfaEvidence::NotProven],
    'hwk only' => [['amr' => ['hwk'], 'auth_time' => $now->getTimestamp() - 10], MfaEvidence::NotProven],
    'two possession factors' => [['amr' => ['otp', 'hwk'], 'auth_time' => $now->getTimestamp()], MfaEvidence::NotProven],
    'unknown values' => [['amr' => ['face', 'user'], 'auth_time' => $now->getTimestamp()], MfaEvidence::NotProven],
    'amr missing' => [['auth_time' => $now->getTimestamp() - 10], MfaEvidence::NotProven],
    'amr no array' => [['amr' => 'mfa', 'auth_time' => $now->getTimestamp() - 10], MfaEvidence::NotProven],
    'amr a map' => [['amr' => ['first' => 'mfa'], 'auth_time' => $now->getTimestamp() - 10], MfaEvidence::NotProven],
    'amr with non-strings' => [['amr' => [1, true, null], 'auth_time' => $now->getTimestamp()], MfaEvidence::NotProven],
    'auth_time missing' => [['amr' => ['mfa']], MfaEvidence::Stale],
    'auth_time no integer' => [['amr' => ['mfa'], 'auth_time' => (string) $now->getTimestamp()], MfaEvidence::Stale],
    'auth_time 361 s old at max_age 300' => [['amr' => ['mfa'], 'auth_time' => $now->getTimestamp() - 361], MfaEvidence::Stale],
    'auth_time 360 s old is still in the leeway' => [['amr' => ['mfa'], 'auth_time' => $now->getTimestamp() - 360], MfaEvidence::Proven],
    'auth_time in the future beyond the leeway' => [['amr' => ['mfa'], 'auth_time' => $now->getTimestamp() + 61], MfaEvidence::Stale],
]);

it('reports a stale sign-in as stale even when amr is missing', function () use ($now) {
    expect(app(AmrEvaluator::class)->evaluate(['auth_time' => $now->getTimestamp() - 3600], 300, $now))->toBe(MfaEvidence::Stale);
});

it('takes the leeway it is given', function () use ($now) {
    $claims = ['amr' => ['mfa'], 'auth_time' => $now->getTimestamp() - 310];

    expect(app(AmrEvaluator::class)->evaluate($claims, 300, $now, 0))->toBe(MfaEvidence::Stale)
        ->and(app(AmrEvaluator::class)->evaluate($claims, 300, $now, 10))->toBe(MfaEvidence::Proven);
});
