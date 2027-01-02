<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Session\MergingEncryptedStore;
use App\Session\MergingStore;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\EncryptedStore;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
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
    useSessionStorage($encrypt);

    expect(otherProcessStore())->toBeInstanceOf($class);
})->with([[true, MergingEncryptedStore::class], [false, MergingStore::class]]);

it('merges unencrypted sessions too', function () {
    useSessionStorage(false);
    $id = savedSession(['a' => 1]);
    [$one, $two] = [loadedSession($id), loadedSession($id)];
    $two->put('b', 2);
    $two->save();
    $one->put('c', 3);
    $one->save();

    expect(loadedSession($id)->only(['a', 'b', 'c']))->toEqual(['a' => 1, 'b' => 2, 'c' => 3]);
});

it('keeps the CSRF token and the previous page another request set', function () {
    useSessionStorage();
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
});

it('keeps a message flashed for the next request while another request runs', function () {
    useSessionStorage();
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
});

it('keeps what others stored when the session gets a new id', function () {
    useSessionStorage();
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
});

it('writes nothing under a new id once the old session has ended', function (bool $destroy) {
    useSessionStorage();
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
})->with([true, false]);

it('signs out in a request whose session already got a new id elsewhere', function () {
    useSessionStorage();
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
    useSessionStorage();
    $id = savedSession(['login_web_x' => 1]);
    $running = loadedSession($id);
    DB::table('sessions')->where('id', $id)->delete();

    $running->put('note', 1);
    $running->save();

    expect($running->hasEnded())->toBeTrue()
        ->and(DB::table('sessions')->where('id', $id)->exists())->toBeFalse();
});

it('stores and names a new session', function () {
    useSessionStorage();

    [, $named] = requestWith(null, fn ($session) => $session->put('a', 1));

    expect($named)->not->toBeNull()->and(loadedSession($named)->get('a'))->toBe(1);
});

it('gives a request with the id of a destroyed session a new one under a new id', function () {
    useSessionStorage();
    $id = savedSession(['login_web_x' => 1]);
    $confirming = loadedSession($id);
    $confirming->migrate(true);
    $confirming->save();

    [, $named] = requestWith($id, fn ($session) => $session->put('a', 1));

    expect($named)->not->toBeNull()->not->toBe($id)
        ->and(loadedSession($named)->get('a'))->toBe(1)
        ->and(loadedSession($named)->get('login_web_x'))->toBeNull()
        ->and(DB::table('sessions')->where('id', $id)->exists())->toBeFalse();
});

it('does not end a session because of the note of a destroyed id a minute later', function () {
    useSessionStorage();
    $id = savedSession(['a' => 1]);
    $gone = loadedSession($id);
    $gone->invalidate();
    $gone->save();

    $this->travel(61)->seconds();
    [, $fresh] = requestWith($id, fn ($session) => $session->put('flow', 1));
    [, $again] = requestWith($id, fn () => null);

    expect($fresh)->toBe($id)->and($again)->toBe($id)->and(loadedSession($id)->get('flow'))->toBe(1);
});

it('writes the stored data back unchanged for a request that changed nothing', function () {
    useSessionStorage();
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
    useSessionStorage();
    $id = savedSession(['a' => 1]);
    $store = loadedSession($id);
    $store->put('a', 2);

    expect(sessionStatements(fn () => $store->save()))->toBe(['select', 'update']);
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
    useSessionStorage();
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

it('is over when the row is destroyed between its read and its write', function (bool $changes) {
    useSessionStorage();
    $id = savedSession(['login_web_x' => 1]);
    $running = loadedSession($id);
    $signOut = loadedSession($id);
    if ($changes) {
        $running->put('late', 1);
    }

    betweenReadAndWrite($running, fn () => $signOut->invalidate());

    expect($running->hasEnded())->toBeTrue()
        ->and(DB::table('sessions')->where('id', $id)->exists())->toBeFalse();
})->with([true, false]);

it('keeps a message set again with the same text when another request ages the old one', function (string $key, mixed $value, bool $setAgainFirst) {
    useSessionStorage();
    $id = savedSession();
    $first = loadedSession($id);
    $first->flash($key, $value);
    $first->save();

    $again = loadedSession($id);
    $ageing = loadedSession($id);
    $again->flash($key, $value);
    foreach ($setAgainFirst ? [$again, $ageing] : [$ageing, $again] as $store) {
        $store->save();
    }

    $next = loadedSession($id);
    expect($next->get($key))->toBe($value);
    $next->save();
    expect(loadedSession($id)->get($key))->toBeNull()
        // The stamp that told the two apart goes with its message.
        ->and(loadedSession($id)->get('_flash.stamp'))->toBeEmpty();
})->with([
    'a plain key' => ['status', 'saved'],
    'a key with a dot, as the toast has' => ['inertia.flash_data', ['toast' => ['message' => 'saved']]],
])->with([true, false]);

it('keeps a replaced message expiring when another request ages the old one', function (bool $replacedFirst) {
    useSessionStorage();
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
})->with([true, false]);

it('keeps a message another request flashed when the session gets a new id', function (bool $destroy) {
    useSessionStorage();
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
})->with([true, false]);

it('keeps a message another request replaced when the session gets a new id', function () {
    useSessionStorage();
    $id = savedSession();
    $first = loadedSession($id);
    $first->flash('status', 'old');
    $first->save();

    $confirming = loadedSession($id);
    $post = loadedSession($id);
    $post->flash('status', 'new');
    $post->save();
    $confirming->migrate(true);
    $confirming->save();

    $next = loadedSession($confirming->getId());
    expect($next->get('status'))->toBe('new');
    $next->save();
    expect(loadedSession($confirming->getId())->get('status'))->toBeNull();
});

it('keeps the validation errors another request flashed when the session gets a new id', function (bool $hadErrors) {
    useSessionStorage();
    $id = savedSession();
    $bag = fn (string $message) => (new ViewErrorBag)->put('default', new MessageBag(['code' => [$message]]));
    if ($hadErrors) {
        $first = loadedSession($id);
        $first->flash('errors', $bag('old'));
        $first->save();
    }
    $confirming = loadedSession($id);
    $post = loadedSession($id);
    $post->flash('errors', $bag('wrong'));
    $post->save();
    $confirming->migrate(true);
    $confirming->save();

    expect(loadedSession($confirming->getId())->get('errors')?->getBag('default')->first('code'))->toBe('wrong');
})->with([false, true]);

it('sends no token cookie when another request replaced the token', function () {
    useSessionStorage();
    $id = savedSession(['a' => 1]);

    [$cookies, $named] = requestWith($id, function () use ($id): void {
        $other = loadedSession($id);
        $other->regenerateToken();
        $other->save();
    });

    expect($named)->toBe($id)
        ->and(array_map(fn (Cookie $cookie) => $cookie->getName(), $cookies))->not->toContain('XSRF-TOKEN');
});

it('sends the token cookie of a request that replaced the token itself', function () {
    useSessionStorage();
    $id = savedSession(['a' => 1]);

    [$cookies] = requestWith($id, fn ($session) => $session->regenerateToken());

    expect(array_map(fn (Cookie $cookie) => $cookie->getName(), $cookies))->toContain('XSRF-TOKEN');
});

/** Runs $before once, right before the first statement that deletes from the sessions table. */
function beforeFirstDelete(Closure $before): void
{
    $done = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$done, $before): void {
        if (! $done && str_starts_with($query, 'delete') && str_contains($query, '"sessions"')) {
            $done = true;
            $before();
        }
    });
}

it('does not carry a sign-in on that was revoked before the old row was deleted', function (bool $destroy) {
    useSessionStorage();
    $id = savedSession(['login_web_x' => 1]);
    $confirming = loadedSession($id);
    // Slower than any deadline, then revoked: what only reads before it deletes has nothing left to rely on.
    beforeFirstDelete(function () use ($id): void {
        usleep(1_100_000);
        DB::table('sessions')->where('id', $id)->delete();
    });

    $confirming->migrate($destroy);
    $confirming->save();

    expect($confirming->hasEnded())->toBeTrue()
        ->and(loadedSession($confirming->getId())->get('login_web_x'))->toBeNull();
})->with([true, false]);

it('leaves no row under the old id, asked to destroy it or not', function (bool $destroy) {
    useSessionStorage();
    $id = savedSession(['login_web_x' => 1]);
    $confirming = loadedSession($id);

    $confirming->migrate($destroy);
    $confirming->save();

    expect(DB::table('sessions')->where('id', $id)->exists())->toBeFalse()
        ->and(loadedSession($confirming->getId())->get('login_web_x'))->toBe(1);
})->with([true, false]);

it('does not carry on a session that had expired when it got a new id', function () {
    useSessionStorage();
    $id = savedSession(['login_web_x' => 1]);
    $confirming = loadedSession($id);
    DB::table('sessions')->where('id', $id)->update(['last_activity' => now()->subMinutes((int) config('session.lifetime') + 1)->getTimestamp()]);

    $confirming->migrate(true);
    $confirming->save();

    expect($confirming->hasEnded())->toBeTrue()
        ->and(loadedSession($confirming->getId())->get('login_web_x'))->toBeNull();
});

it('gives up on a row that changes under every try, leaves it as it is and reports it', function () {
    useSessionStorage();
    $id = savedSession(['a' => 1]);
    $running = loadedSession($id);
    $running->put('mine', 1);
    $changed = 0;
    DB::connection()->beforeExecuting(function (string $query) use ($id, &$changed): void {
        if (str_starts_with($query, 'update "sessions"') && str_contains($query, '"payload" = ?') && str_contains($query, 'and "payload"')) {
            DB::table('sessions')->where('id', $id)->update(['payload' => base64_encode((string) json_encode(['n' => ++$changed]))]);
        }
    });
    Exceptions::fake();

    $running->save();

    expect($changed)->toBeGreaterThanOrEqual(3)
        ->and($running->hasEnded())->toBeFalse()
        ->and(base64_decode((string) DB::table('sessions')->where('id', $id)->value('payload')))->toBe('{"n":'.$changed.'}');
    Exceptions::assertReported(RuntimeException::class);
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
    [Store::class, 'flash', '40e773890e5ed9c5'],
    [Store::class, 'ageFlashData', 'e61039ca9bd34a22'],
    [Store::class, 'marshalErrorBag', '1e4350e65a22b7bd'],
    [Store::class, 'prepareErrorBagForSerialization', 'cd65741635273c02'],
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
    [DatabaseSessionHandler::class, 'expired', '2a6cdb358461bcbc'],
    [DatabaseSessionHandler::class, 'write', 'a3318926571a6062'],
    [DatabaseSessionHandler::class, 'destroy', '6b0517bd5b2a46fb'],
    [DatabaseSessionHandler::class, 'performInsert', '6ce0b6fd0745616f'],
    [SessionGuard::class, 'updateSession', '9d095546633f2005'],
    [StartSession::class, 'storeCurrentUrl', '736eefc99f59f623'],
    [StartSession::class, 'addCookieToResponse', 'f4a166fe35b3c613'],
    [StartSession::class, 'getCookieExpirationDate', '1ef372b4721bd188'],
    // The cookie StartSession names itself.
    [PreventRequestForgery::class, 'newCookie', '87164d4005dce4df'],
]);
