<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Session\MergingEncryptedStore;
use App\Session\MergingStore;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\EncryptedStore;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/*
| The rest of what a session save holds (ADR-0043), with two stores of one session as in SessionSaveTest.
*/

/** The statements on the sessions table while $work runs, by their first word. */
function sessionStatements(Closure $work): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $work();
    $seen = [];
    foreach (DB::getQueryLog() as $query) {
        if (str_contains($query['query'], '"sessions"')) {
            $seen[] = strtok($query['query'], ' ');
        }
    }
    DB::disableQueryLog();

    return $seen;
}

/**
 * One request of the session $id through StartSession; $during runs while it is under way.
 *
 * @return array{0: list<Cookie>, 1: string|null} the session cookies of the answer, and the id it names
 */
function requestWith(?string $id, Closure $during): array
{
    $name = (string) config('session.cookie');
    $request = Request::create('/', 'GET', [], $id === null ? [] : [$name => $id]);
    $response = app(StartSession::class)->handle($request, function (Request $request) use ($during): Response {
        $during($request->session());
        $response = new Response('ok');
        $response->headers->setCookie(new Cookie('XSRF-TOKEN', (string) $request->session()->token()));

        return $response;
    });
    $named = array_values(array_filter($response->headers->getCookies(), fn (Cookie $cookie) => $cookie->getName() === $name));

    return [$response->headers->getCookies(), $named === [] ? null : (string) $named[0]->getValue()];
}

it('uses a merging store for every session kept on the server, encrypted or not', function (bool $encrypt, string $class) {
    useSessionStorage('database', $encrypt);

    expect(otherProcessStore())->toBeInstanceOf($class);
})->with([[true, MergingEncryptedStore::class], [false, MergingStore::class]]);

it('merges unencrypted sessions too', function (string $storage) {
    useSessionStorage($storage, false);
    $id = savedSession(['a' => 1]);
    [$one, $two] = [loadedSession($id), loadedSession($id)];
    $two->put('b', 2);
    $two->save();
    $one->put('c', 3);
    $one->save();

    expect(loadedSession($id)->only(['a', 'b', 'c']))->toEqual(['a' => 1, 'b' => 2, 'c' => 3]);
})->with('session storage');

it('keeps the CSRF token and the previous page another request set', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession();
    $idle = loadedSession($id);
    $other = loadedSession($id);
    $other->regenerateToken();
    $other->setPreviousUrl('https://example.invalid/account');
    $other->save();
    $idle->put('note', 1);
    $idle->save();

    expect(loadedSession($id)->token())->toBe($other->token())
        ->and(loadedSession($id)->previousUrl())->toBe('https://example.invalid/account');
})->with('session storage');

it('keeps a message flashed for the next request while another request runs', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession();
    $reload = loadedSession($id);
    $post = loadedSession($id);
    $post->flash('status', 'saved');
    $post->save();
    $reload->save();

    $next = loadedSession($id);
    expect($next->get('status'))->toBe('saved');
    $next->save();
    expect(loadedSession($id)->get('status'))->toBeNull();
})->with('session storage');

it('keeps what others stored when the session gets a new id', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession(['login_web_x' => 1]);
    $confirming = loadedSession($id);
    $other = loadedSession($id);
    $other->put('confirmation.flows.add_passkey', ['n' => 1]);
    $other->save();

    $confirming->put('confirmation.proofs.remove_passkey', ['n' => 2]);
    $confirming->migrate(true);
    $confirming->save();

    expect($confirming->hasEnded())->toBeFalse()
        ->and(loadedSession($confirming->getId())->get('confirmation'))->toEqual(['flows' => ['add_passkey' => ['n' => 1]], 'proofs' => ['remove_passkey' => ['n' => 2]]])
        ->and(loadedSession($id)->get('login_web_x'))->toBeNull();
})->with('session storage');

it('writes nothing under a new id once the old session has ended', function (string $storage, bool $destroy) {
    useSessionStorage($storage);
    $id = savedSession(['login_web_x' => 1]);
    $running = loadedSession($id);
    $signOut = loadedSession($id);
    $signOut->invalidate();
    $signOut->save();

    $running->migrate($destroy);
    $running->save();

    expect($running->hasEnded())->toBeTrue()
        ->and(loadedSession($running->getId())->get('login_web_x'))->toBeNull()
        ->and(loadedSession($id)->get('login_web_x'))->toBeNull();
})->with('session storage')->with([true, false]);

it('signs out in a request whose session already got a new id elsewhere', function () {
    useSessionStorage('database');
    $id = savedSession(['login_web_x' => 1]);
    $signOut = loadedSession($id);
    $confirming = loadedSession($id);
    $confirming->migrate(true);
    $confirming->save();

    $signOut->invalidate();
    $signOut->save();

    expect($signOut->hasEnded())->toBeFalse()
        ->and(loadedSession($signOut->getId())->get('login_web_x'))->toBeNull();
});

it('treats a session deleted from the table as ended', function () {
    useSessionStorage('database');
    $id = savedSession(['login_web_x' => 1]);
    $running = loadedSession($id);
    DB::table('sessions')->where('id', $id)->delete();

    $running->put('note', 1);
    $running->save();

    expect($running->hasEnded())->toBeTrue()
        ->and(DB::table('sessions')->where('id', $id)->exists())->toBeFalse();
});

it('stores and names a new session', function (string $storage) {
    useSessionStorage($storage);

    [, $named] = requestWith(null, fn ($session) => $session->put('a', 1));

    expect($named)->not->toBeNull()->and(loadedSession($named)->get('a'))->toBe(1);
})->with('session storage');

it('answers a late request with the id of a destroyed session without a cookie or a token', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession(['login_web_x' => 1]);
    $confirming = loadedSession($id);
    $confirming->migrate(true);
    $confirming->save();

    [$cookies, $named] = requestWith($id, fn () => null);

    expect($named)->toBeNull()
        ->and(array_map(fn (Cookie $cookie) => $cookie->getName(), $cookies))->not->toContain('XSRF-TOKEN')
        ->and(loadedSession($id)->all())->not->toHaveKey('_previous');
})->with('session storage');

it('lets a request with a dead id sign in, and gives it a new id a minute later', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession(['a' => 1]);
    $gone = loadedSession($id);
    $gone->invalidate();
    $gone->save();

    [, $signedIn] = requestWith($id, fn ($session) => $session->regenerate(true));
    expect($signedIn)->not->toBeNull()->and($signedIn)->not->toBe($id);

    $this->travel(61)->seconds();
    [, $fresh] = requestWith($id, fn ($session) => $session->put('flow', 1));
    expect($fresh)->not->toBeNull()->and($fresh)->not->toBe($id);

    // The note of the destroyed id must not end the session that came after it.
    [, $again] = requestWith($fresh, fn () => null);
    expect($again)->toBe($fresh)->and(loadedSession($fresh)->get('flow'))->toBe(1);
})->with('session storage');

it('writes the stored data back unchanged for a request that changed nothing', function () {
    useSessionStorage('database');
    $id = savedSession(['a' => 1]);
    // Once more, so that the flash lists are as a loaded session leaves them.
    loadedSession($id)->save();
    $payload = DB::table('sessions')->where('id', $id)->value('payload');
    $idle = loadedSession($id);

    $statements = sessionStatements(fn () => $idle->save());

    expect(DB::table('sessions')->where('id', $id)->value('payload'))->toBe($payload)
        ->and($statements)->toBe(['select', 'update']);
});

it('reads the session once more when it saves, changed or not', function () {
    useSessionStorage('database');
    $id = savedSession(['a' => 1]);
    $store = loadedSession($id);
    $store->put('a', 2);

    expect(sessionStatements(fn () => $store->save()))->toBe(['select', 'update']);
});

it('saves a cache based session without the lock after a second, with nothing lost and nothing revived', function () {
    useSessionStorage('cache handler');
    $id = savedSession(['a' => 1]);
    [$one, $two] = [loadedSession($id), loadedSession($id)];
    $two->put('b', 2);
    $two->save();
    $held = Cache::lock('session.write.'.hash('sha256', $id), 30);
    expect($held->get())->toBeTrue();
    $one->put('c', 3);

    $started = hrtime(true);
    $one->save();

    expect((hrtime(true) - $started) / 1e9)->toBeGreaterThanOrEqual(1.0)->toBeLessThan(2.5)
        ->and(loadedSession($id)->only(['a', 'b', 'c']))->toEqual(['a' => 1, 'b' => 2, 'c' => 3]);

    $running = loadedSession($id);
    $signOut = loadedSession($id);
    $signOut->invalidate();
    $signOut->save();
    $running->put('late', 1);
    $running->save();
    $held->release();

    expect(loadedSession($id)->all())->not->toHaveKey('late')->not->toHaveKey('a');
});

it('writes nothing without the lock for a request that changed nothing', function () {
    useSessionStorage('cache handler');
    $id = savedSession(['a' => 1]);
    loadedSession($id)->save();
    $idle = loadedSession($id);
    $held = Cache::lock('session.write.'.hash('sha256', $id), 30);
    expect($held->get())->toBeTrue();

    $written = [];
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written): void {
        $written[] = $event->key;
    });
    $idle->save();
    $held->release();

    expect($written)->not->toContain($id);
});

/** Runs $between once, right after the save of $store has read the sessions table. */
function betweenReadAndWrite(Store $store, Closure $between): void
{
    $done = false;
    DB::listen(function ($query) use (&$done, $between): void {
        if (! $done && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"sessions"')) {
            $done = true;
            $between();
        }
    });
    $store->save();
}

it('reads again when the row changed between its read and its write', function (bool $changes) {
    useSessionStorage('database');
    $id = savedSession(['a' => 1]);
    $one = loadedSession($id);
    $two = loadedSession($id);
    $two->put('b', 2);
    if ($changes) {
        $one->put('c', 3);
    }

    betweenReadAndWrite($one, fn () => $two->save());

    expect(loadedSession($id)->only(['a', 'b', 'c']))->toEqual(['a' => 1, 'b' => 2] + ($changes ? ['c' => 3] : []));
})->with([true, false]);

it('is over when the row is destroyed between its read and its write', function () {
    useSessionStorage('database');
    $id = savedSession(['login_web_x' => 1]);
    $running = loadedSession($id);
    $signOut = loadedSession($id);
    $running->put('late', 1);

    betweenReadAndWrite($running, fn () => $signOut->invalidate());

    expect($running->hasEnded())->toBeTrue()
        ->and(DB::table('sessions')->where('id', $id)->exists())->toBeFalse();
});

it('keeps a replaced message expiring when another request ages the old one', function (string $storage, bool $replacedFirst) {
    useSessionStorage($storage);
    $id = savedSession();
    $first = loadedSession($id);
    $first->flash('status', 'old');
    $first->save();

    $replacing = loadedSession($id);
    $ageing = loadedSession($id);
    $replacing->flash('status', 'new');
    foreach ($replacedFirst ? [$replacing, $ageing] : [$ageing, $replacing] as $store) {
        $store->save();
    }

    $next = loadedSession($id);
    expect($next->get('status'))->toBe('new');
    $next->save();
    expect(loadedSession($id)->get('status'))->toBeNull();
})->with('session storage')->with([true, false]);

it('keeps a message another request flashed when the session gets a new id', function (string $storage, bool $destroy) {
    useSessionStorage($storage);
    $id = savedSession(['a' => 1]);
    $confirming = loadedSession($id);
    $post = loadedSession($id);
    $post->flash('status', 'saved');
    $post->save();

    $confirming->migrate($destroy);
    $confirming->save();

    $next = loadedSession($confirming->getId());
    expect($next->get('status'))->toBe('saved');
    $next->save();
    expect(loadedSession($confirming->getId())->get('status'))->toBeNull();
})->with('session storage')->with([true, false]);

it('sends no token cookie when another request replaced the token', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession(['a' => 1]);

    [$cookies, $named] = requestWith($id, function () use ($id): void {
        $other = loadedSession($id);
        $other->regenerateToken();
        $other->save();
    });

    expect($named)->toBe($id)
        ->and(array_map(fn (Cookie $cookie) => $cookie->getName(), $cookies))->not->toContain('XSRF-TOKEN');
})->with('session storage');

it('sends the token cookie of a request that replaced the token itself', function (string $storage) {
    useSessionStorage($storage);
    $id = savedSession(['a' => 1]);

    [$cookies] = requestWith($id, fn ($session) => $session->regenerateToken());

    expect(array_map(fn (Cookie $cookie) => $cookie->getName(), $cookies))->toContain('XSRF-TOKEN');
})->with('session storage');

it('destroys a session again that was destroyed between the read and the write of a cache based store', function () {
    useSessionStorage('cache handler');
    $id = savedSession(['login_web_x' => 1]);
    $running = loadedSession($id);
    // What a destroy leaves, as if it ran right after this request read the session.
    Cache::put('session.ended.'.hash('sha256', $id), now()->getTimestamp(), 600);
    $running->put('late', 1);
    $running->save();

    expect($running->hasEnded())->toBeTrue()
        ->and(loadedSession($id)->get('login_web_x'))->toBeNull();
});

/*
| MergesOnSave and StartSession replace or lean on these parts of the framework. A change in one of them has to be
| read against ADR-0043 before its hash is updated here.
*/
it('notices when the framework changes a part the merge replaces', function (string $class, string $method, string $hash) {
    $reflection = new ReflectionMethod($class, $method);
    $lines = file((string) $reflection->getFileName());
    $source = implode('', array_slice((array) $lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));

    expect(substr(hash('sha256', $source), 0, 16))->toBe($hash, "{$class}::{$method} changed");
})->with([
    [Store::class, 'save', '2cdd24c1b99c939d'],
    [Store::class, 'flush', '3ec2383c7a36f25e'],
    [Store::class, 'invalidate', '471f6eb02d16ff05'],
    [Store::class, 'regenerate', '4e304166ed73bfec'],
    [Store::class, 'migrate', '449e4b3111c8c3e7'],
    [Store::class, 'start', '77a00a951f189a30'],
    [Store::class, 'loadSession', 'df29b559dad7355b'],
    [Store::class, 'readFromHandler', '3bfcc79c51de8176'],
    [EncryptedStore::class, 'prepareForStorage', '37738b590e983785'],
    [EncryptedStore::class, 'prepareForUnserialize', '9ffe3755b57d5cc9'],
    [SessionManager::class, 'buildSession', '17e29ac56748d677'],
    [StartSession::class, 'handleStatefulRequest', '3e7908300cf5a1f3'],
    [StartSession::class, 'saveSession', '5b06b91a64b78851'],
    [SessionManager::class, 'createDatabaseDriver', '2b7402f1a6c4d92b'],
    [DatabaseSessionHandler::class, 'read', '9a4ac5326b7ad3ad'],
    [DatabaseSessionHandler::class, 'performUpdate', 'af2204d40027c238'],
    [DatabaseSessionHandler::class, 'getDefaultPayload', '0c79d67e1665c2cf'],
]);
