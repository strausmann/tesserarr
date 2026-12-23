<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Security\HstsMaxAge;
use App\Support\SelfTest\Checks\HstsCheck;
use Illuminate\Support\Env;
use Psr\Log\LoggerInterface;

// TESSERARR_HSTS_MAX_AGE (ADR-0023, point 5): a whole number of seconds sends HSTS, "0" the withdrawal, not set and
// empty nothing. Anything else sends nothing too, and says so (the self-test, the log); a negative number is never
// read as 0, because 0 withdraws what a browser remembers. The tests read the variable through the configuration
// file, not through config(): that is the path an operator's setting takes.

/** What config/tesserarr.php makes of the variable: null when it is not set. */
function hstsConfigFor(?string $value): array
{
    $repository = Env::getRepository();
    $repository->clear('TESSERARR_HSTS_MAX_AGE');
    if ($value !== null) {
        $repository->set('TESSERARR_HSTS_MAX_AGE', $value);
    }
    try {
        $config = require base_path('config/tesserarr.php');
    } finally {
        $repository->clear('TESSERARR_HSTS_MAX_AGE');
    }

    return ['max_age' => $config['hsts_max_age'], 'setting' => $config['hsts_max_age_setting']];
}

it('reads the variable into the header value: only a whole number of seconds is one', function (?string $set, ?int $max) {
    expect(hstsConfigFor($set)['max_age'])->toBe($max);
})->with([
    'not set' => [null, null],
    'empty' => ['', null],
    'blanks' => ['  ', null],
    'zero, the withdrawal' => ['0', 0],
    'five minutes' => ['300', 300],
    'a year' => ['31536000', 31536000],
    'with blanks around' => [' 300 ', 300],
    'a unit' => ['300s', null],
    'a word' => ['abc', null],
    'negative, never read as 0' => ['-5', null],
    'a fraction' => ['1.5', null],
    'a sign' => ['+5', null],
]);

it('calls a value that is none a mistake, and not set or empty none', function (?string $set, bool $mistake) {
    expect(HstsMaxAge::isMistake(hstsConfigFor($set)['setting']))->toBe($mistake);
})->with([
    'not set' => [null, false],
    'empty' => ['', false],
    'zero' => ['0', false],
    'a number' => ['300', false],
    'a unit' => ['300s', true],
    'a word' => ['abc', true],
    'negative' => ['-5', true],
]);

it('shows a mistake in the self-test as a warning and a valid or missing value as ok', function (?string $set, string $status) {
    config(['tesserarr.hsts_max_age_setting' => hstsConfigFor($set)['setting']]);

    $result = (new HstsCheck)->run();

    expect($result->id)->toBe('hsts')
        ->and($result->status->value)->toBe($status);
    if ($status === 'warn') {
        expect($result->code)->toBe('invalid');
    }
})->with([
    'not set' => [null, 'ok'],
    'empty' => ['', 'ok'],
    'a number' => ['300', 'ok'],
    'a unit' => ['300s', 'warn'],
    'negative' => ['-5', 'warn'],
]);

it('writes one warning to the log for a mistake and none for a value or no value, without the value', function (?string $set, bool $warned) {
    $messages = [];
    $log = Mockery::mock(LoggerInterface::class);
    $log->shouldReceive('warning')->andReturnUsing(function (string $message) use (&$messages) {
        $messages[] = $message;
    });

    $written = HstsMaxAge::warn($log, hstsConfigFor($set)['setting']);

    expect($written)->toBe($warned)
        ->and($messages)->toHaveCount($warned ? 1 : 0);
    foreach ($messages as $message) {
        expect($message)->toContain('TESSERARR_HSTS_MAX_AGE')->not->toContain((string) $set);
    }
})->with([
    'not set' => [null, false],
    'empty' => ['', false],
    'a number' => ['300', false],
    'a unit' => ['300s', true],
    'negative' => ['-5', true],
]);
