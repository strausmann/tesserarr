<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
| The key of a connection (task 19) is written and used, never shown. A marker
| key goes through every way in and out: the pages, the session API, the test,
| an exception of the HTTP client that carries the address and the headers, the
| log, the audit entries and the table.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->logFile = storage_path('logs/connections-probe-'.bin2hex(random_bytes(4)).'.log');
    config(['logging.default' => 'probe', 'logging.channels.probe' => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'debug']]);
});

afterEach(function () {
    @unlink($this->logFile);
});

it('never returns or logs the api key', function () {
    Http::fake(['*' => Http::response(['version' => '4.0.9.2244'], 200)]);
    $this->actingAs($this->operator)->post('/admin/connections', ['kind' => 'sonarr', 'slug' => 'leak', 'name' => 'Leak', 'base_url' => 'http://leak.example.invalid:8989', 'api_key' => CONNECTION_KEY_MARKER]);
    // The client's own exception carries the address and the headers: it must stay inside.
    Http::fake(fn (Request $request) => throw new ConnectionException('cURL error 7: Failed to connect to '.$request->url().' headers '.json_encode($request->headers())));

    $answers = [
        // The typed values, tested before they are stored (and a save that the test stops), answer with the result only.
        $this->actingAs($this->operator)->postJson('/api/v1/app/connections/test', ['kind' => 'sonarr', 'slug' => 'leak', 'base_url' => 'http://leak.example.invalid:8989', 'api_key' => CONNECTION_KEY_MARKER], ['X-Requested-With' => 'tesserarr'])->getContent(),
        $this->actingAs($this->operator)->post('/admin/connections', ['kind' => 'sonarr', 'slug' => 'leak-2', 'name' => 'Leak 2', 'base_url' => 'http://leak.example.invalid:8989', 'api_key' => CONNECTION_KEY_MARKER])->getContent(),
        $this->actingAs($this->operator)->post('/api/v1/app/connections/leak/test', [], ['X-Requested-With' => 'tesserarr'])->getContent(),
        $this->actingAs($this->operator)->get('/connections')->getContent(),
        $this->actingAs($this->operator)->get('/admin/connections/leak')->getContent(),
        $this->actingAs($this->operator)->get('/status')->getContent(),
        $this->actingAs($this->operator)->get('/audit')->getContent(),
        $this->actingAs($this->operator)->get('/dashboard')->getContent(),
    ];
    $console = (function () {
        $this->artisan('tesserarr:connection:test', ['slug' => 'leak'])->run();

        return Artisan::output();
    })->call($this);
    logger()->debug('probe end');

    foreach ($answers as $i => $answer) {
        expect($answer)->not->toContain(CONNECTION_KEY_MARKER, 'answer '.$i);
    }
    expect($console)->not->toContain(CONNECTION_KEY_MARKER)
        ->and(file_get_contents($this->logFile))->not->toContain(CONNECTION_KEY_MARKER)
        ->and(json_encode(AuditEntry::query()->get()->toArray()))->not->toContain(CONNECTION_KEY_MARKER)
        ->and(json_encode(Connection::query()->sole()->last_status))->not->toContain(CONNECTION_KEY_MARKER);
    // The table holds it only encrypted.
    expect(json_encode(DB::table('connections')->get()->all()))->not->toContain(CONNECTION_KEY_MARKER);
});

it('keeps the key out of the serialised model', function () {
    $c = connectionOf(ConnectionKind::Plex);

    expect($c->toArray())->not->toHaveKey('api_key')
        ->and($c->toJson())->not->toContain(CONNECTION_KEY_MARKER)
        ->and(json_encode($c))->not->toContain(CONNECTION_KEY_MARKER)
        ->and((string) $c->fresh()->toJson())->not->toContain(CONNECTION_KEY_MARKER)
        ->and(var_export($c->getHidden(), true))->toContain('api_key');
});

it('never echoes the key when the address is refused', function () {
    $response = $this->actingAs($this->operator)->post('/admin/connections', ['kind' => 'sonarr', 'slug' => 'bad', 'name' => 'Bad', 'base_url' => 'http://'.CONNECTION_KEY_MARKER.'@x.example.invalid', 'api_key' => CONNECTION_KEY_MARKER]);

    $response->assertSessionHasErrors('base_url');
    $errors = json_encode(session('errors')->getBag('default')->all());
    expect($errors)->not->toContain(CONNECTION_KEY_MARKER);
    // Neither the old input flashed to the next page.
    expect(json_encode(session()->all()))->not->toContain(CONNECTION_KEY_MARKER);
});

it('does not flash the key back after a refused form', function () {
    $this->actingAs($this->operator)->post('/admin/connections', ['kind' => 'sonarr', 'slug' => 'Bad Slug', 'name' => 'Bad', 'base_url' => 'http://x.example.invalid', 'api_key' => CONNECTION_KEY_MARKER]);

    expect(json_encode(session()->all()))->not->toContain(CONNECTION_KEY_MARKER);
});
