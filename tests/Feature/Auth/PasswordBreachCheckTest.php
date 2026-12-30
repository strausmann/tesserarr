<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/*
| The check of a new password against known data breaches
| (api.pwnedpasswords.com, TESSERARR_PASSWORD_BREACH_CHECK): only the first
| five characters of the password's SHA-1 hash are sent, a service that does
| not answer never stops a password, and off means no request at all.
*/

const BREACH_PASSWORD = 'Correct-Horse-7-Battery';

beforeEach(function () {
    // The defaults apply in production only (AppServiceProvider).
    $this->app['env'] = 'production';
    Http::preventStrayRequests();
});

function passwordPasses(string $password = BREACH_PASSWORD): bool
{
    return Validator::make(['password' => $password], ['password' => [Password::defaults()]])->passes();
}

/** @return array{string, string} the five characters that are sent and the rest of the hash */
function hashParts(string $password = BREACH_PASSWORD): array
{
    $hash = strtoupper(sha1($password));

    return [substr($hash, 0, 5), substr($hash, 5)];
}

it('is on unless the operator switches it off', function () {
    $shipped = (require base_path('config/tesserarr.php'))['password_breach_check'];

    expect($shipped['enabled'])->toBeTrue()->and($shipped['timeout'])->toBe(5);
});

it('sends the first five characters of the hash, and refuses a password that was leaked', function () {
    [$prefix, $rest] = hashParts();
    $timeout = null;
    Http::fake(function (Request $request, array $options) use ($rest, &$timeout) {
        $timeout = $options['timeout'];

        return Http::response($rest.":42\n");
    });

    expect(passwordPasses())->toBeFalse()->and($timeout)->toBe(5);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.pwnedpasswords.com/range/'.$prefix && $request->body() === '');
});

it('accepts a password that is in no leak', function () {
    Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('0', 35).':1')]);

    expect(passwordPasses())->toBeTrue();
});

it('accepts the password when the service answers with an error or not at all', function (Closure $answer) {
    Http::fake($answer);

    expect(passwordPasses())->toBeTrue();
})->with([
    'an error' => [fn () => fn () => Http::response('', 503)],
    'no answer in time' => [fn () => fn () => throw new ConnectionException('timed out')],
]);

it('logs an outage as a warning with the error class only, never with a part of the hash', function () {
    [$prefix] = hashParts();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event;
    });
    Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://api.pwnedpasswords.com/range/'.$prefix));

    expect(passwordPasses())->toBeTrue()
        ->and($logged)->toHaveCount(1)
        ->and($logged[0]->level)->toBe('warning')
        ->and($logged[0]->context)->toBe(['error' => ConnectionException::class])
        ->and($logged[0]->message.json_encode($logged[0]->context))->not->toContain($prefix);
});

it('asks nothing when the operator switched it off, and keeps the other rules', function () {
    config(['tesserarr.password_breach_check.enabled' => false]);
    Http::fake();

    expect(passwordPasses())->toBeTrue()
        ->and(passwordPasses('short'))->toBeFalse();
    Http::assertNothingSent();
});
