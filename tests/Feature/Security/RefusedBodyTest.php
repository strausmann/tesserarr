<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Http\Middleware\LimitRequestBody;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/*
 * What is refused about a body that passes its size: text that is no JSON, and a large one that would cost far more
 * memory than it weighs (ADR-0044). And how a too long address is answered.
 */

function sendRaw(string $method, string $uri, string $content, string $type = 'application/json')
{
    return test()->call($method, $uri, server: ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_LENGTH' => (string) strlen($content)], content: $content);
}

it('refuses a body sent as JSON that is none, before anything happens', function (string $content) {
    Sanctum::actingAs(User::factory()->operator()->create(), ['invitations.create']);
    $before = DB::table('invitations')->count();

    sendRaw('POST', '/api/v1/invitations', $content)->assertStatus(400)->assertExactJson(['error' => 'invalid_json']);

    expect(DB::table('invitations')->count())->toBe($before);
})->with([
    'broken' => ['{"note": "x"'],
    'no object or list' => ['5'],
    'a string' => ['"x"'],
    'no JSON at all' => ['note=x'],
]);

it('refuses a byte around JSON that is no JSON whitespace', function (string $byte) {
    Sanctum::actingAs(User::factory()->operator()->create(), ['invitations.create']);
    $before = DB::table('invitations')->count();

    foreach (['{"days":500}'.$byte, $byte.'{"days":500}', $byte] as $content) {
        sendRaw('POST', '/api/v1/invitations', $content)->assertStatus(400)->assertExactJson(['error' => 'invalid_json']);
    }

    expect(DB::table('invitations')->count())->toBe($before);
})->with(['NUL' => ["\0"], 'vertical tab' => ["\x0B"], 'form feed' => ["\x0C"], 'byte order mark' => ["\xEF\xBB\xBF"]]);

it('keeps an empty body one without fields', function (string $content) {
    Route::post('/_probe/empty', fn (Request $request) => response()->json(['fields' => count($request->all())]));

    sendRaw('POST', '/_probe/empty', $content)->assertOk()->assertExactJson(['fields' => 0]);
})->with(['', '  ', '{}', '[]']);

it('refuses JSON that is none on a path of the pages too', function () {
    sendRaw('POST', '/login', '{"login":')->assertStatus(400);
});

it('looks into a large body only behind the sign-in, and refuses one that nests deep or holds very many lists', function (string $content, int $status, ?string $error) {
    Route::middleware(['token-api', 'limit.body:1048576'])->post('/api/v1/_probe/batch', fn (Request $request) => response()->json(['ok' => true]));

    expect(asTheServerBuildsIt('POST', '/api/v1/_probe/batch', $content)->getStatusCode())->toBe(401);

    Sanctum::actingAs(User::factory()->create(), ['status.view']);
    $response = asTheServerBuildsIt('POST', '/api/v1/_probe/batch', $content);
    expect($response->getStatusCode())->toBe($status)
        ->and(json_decode((string) $response->getContent(), true)['error'] ?? null)->toBe($error);
})->with([
    'many lists' => ['['.str_repeat('[0],', 30_000).'0]', 400, 'json_too_complex'],
    'many objects' => ['['.str_repeat('{"":0},', 30_000).'0]', 400, 'json_too_complex'],
    'a very long flat list' => ['['.str_repeat('0,', 110_000).'0]', 400, 'json_too_complex'],
    // Commas inside strings do not count.
    'commas inside strings' => ['["'.str_repeat(',', 150_000).'"]', 200, null],
    'deep nesting' => ['{"a":'.str_repeat('[', 40).str_repeat(']', 40).',"pad":"'.str_repeat('a', 70_000).'"}', 400, 'invalid_json'],
    'broken' => ['{"pad":"'.str_repeat('a', 70_000).'"', 400, 'invalid_json'],
    // Brackets in names are no lists: the names of films hold them.
    'brackets inside strings' => ['["'.str_repeat('[x]{', 40_000).'"]', 200, null],
    'as many objects as a full batch of folders' => ['['.str_repeat('{"path":"Show [1080p]/Season 1","entry_count":10},', 2_000).'0]', 200, null],
]);

it('bounds the containers of a large body well above the largest real one', function () {
    expect(LimitRequestBody::MAX_CONTAINERS)->toBeGreaterThanOrEqual(20_000)
        ->and(LimitRequestBody::MAX_DEPTH)->toBeGreaterThanOrEqual(16);
});

it('answers a browser that opens a too long address with a sentence in its language, and the rest with the code', function () {
    $uri = '/login?x='.str_repeat('a', 9_000);

    $page = $this->get($uri, ['Accept' => 'text/html', 'Accept-Language' => 'de-DE,de;q=0.9']);
    $page->assertStatus(414);
    expect($page->getContent())->toStartWith('Diese Adresse ist zu lang.')->and($page->headers->get('Content-Type'))->toStartWith('text/plain');

    $this->getJson($uri)->assertStatus(414)->assertExactJson(['error' => 'uri_too_long']);
    $this->get($uri, ['X-Inertia' => 'true'])->assertStatus(414)->assertExactJson(['error' => 'uri_too_long']);
});
