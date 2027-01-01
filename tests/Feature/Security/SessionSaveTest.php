<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/*
| Two requests of one session, each with a store of its own, as two processes have them: both load, one saves, then
| the other. A session is saved as a whole at the end of a request; what a request did not change must not overwrite
| what another one saved meanwhile (ADR-0043).
|
| Two kinds of session storage: the sessions table, and the cache based handler, which is what a Redis session uses
| too (the image has no Redis client, so the cache behind it is the database cache here).
*/

it('keeps what another request saved while this one ran', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession(['login_web_x' => 1]);
    $reload = loadedSession($id);
    $options = loadedSession($id);

    $options->put('confirmation.passkey_options.add_passkey', 'challenge');
    $options->save();
    $reload->save();

    expect(loadedSession($id)->get('confirmation.passkey_options.add_passkey'))->toBe('challenge');
})->with('session storage');

it('does not bring back a value another request used up', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession(['oidc' => ['flows' => [1 => ['state' => 'abc']]]]);
    $reload = loadedSession($id);
    $callback = loadedSession($id);

    expect($callback->pull('oidc.flows.1'))->not->toBeNull();
    $callback->save();
    $reload->save();

    expect(loadedSession($id)->get('oidc.flows.1'))->toBeNull();
})->with('session storage');

it('does not bring a session back that ended while a request ran', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession(['login_web_x' => 1]);
    $running = loadedSession($id);
    $signOut = loadedSession($id);

    $signOut->invalidate();
    $signOut->save();
    $running->put('something', 'late');
    $running->save();

    expect(loadedSession($id)->all())->not->toHaveKey('login_web_x')
        ->and(loadedSession($id)->get('something'))->toBeNull()
        ->and(DB::table('sessions')->where('id', $id)->exists())->toBeFalse();
})->with('session storage');

it('sends no cookie with the id of a session that ended while the request ran', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession(['login_web_x' => 1]);
    $name = (string) config('session.cookie');
    $request = Request::create('/', 'GET', [], [$name => $id]);

    $response = app(StartSession::class)->handle($request, function () use ($id): Response {
        $signOut = loadedSession($id);
        $signOut->invalidate();
        $signOut->save();

        return new Response('late');
    });

    $sent = array_values(array_filter($response->headers->getCookies(), fn ($cookie) => $cookie->getName() === $name));
    expect($sent)->toBe([]);
})->with('session storage');
