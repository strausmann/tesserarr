<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Connections\ProbeResult;
use App\Mfa\SecurityAction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
| The identifier of a Plex server (task 22c) is what the links of a friend into app.plex.tv are built from. It comes
| from one place only: the authenticated test of the connection, which already asks `GET /` with the token. It is
| written in the same conditional update as the status, never cleared by a failed test, never taken from a request.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->plex = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-a', 'name' => 'Plex A', 'base_url' => 'https://plex-a.example.invalid:32400']);
    $this->stored = fn () => DB::table('connections')->where('id', $this->plex->id)->value('machine_identifier');
});

it('reads the machine identifier from the authenticated probe without an extra request', function () {
    Http::fake(['*' => Http::response(plexRootBody('1.41.2.9200', plexMachineId(1)), 200)]);

    $result = app(ConnectionTester::class)->test($this->plex);

    expect($result->isOk())->toBeTrue()
        ->and($result->serverIdentity)->toBe(plexMachineId(1))
        ->and(($this->stored)())->toBe(plexMachineId(1));
    // The test of a connection is one request, with the token: the identifier comes out of its answer.
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->hasHeader('X-Plex-Token'));
});

it('ignores a machine identifier that is not 40 hex characters or contains / ? #', function (mixed $given) {
    Http::fake(['*' => Http::response(plexRootBody('1.41.2.9200', $given), 200)]);

    $result = app(ConnectionTester::class)->test($this->plex);

    expect($result->isOk())->toBeTrue()
        ->and($result->serverIdentity)->toBeNull()
        ->and(($this->stored)())->toBeNull();
})->with([
    'too short' => 'abc123',
    'too long' => str_repeat('a', 41),
    'not hex' => str_repeat('z', 40),
    'a slash' => str_repeat('a', 39).'/',
    'a question mark' => str_repeat('a', 39).'?',
    'a hash' => str_repeat('a', 39).'#',
    'a line break' => str_repeat('a', 40)."\n",
    'a number' => 12345,
    'a list' => [['x']],
    'empty' => '',
]);

it('discards a machine identifier that is not 40 hex characters without an error class', function () {
    Http::fake(['*' => Http::response(plexRootBody('1.41.2.9200', 'synthetic-machine'), 200)]);

    app(ConnectionTester::class)->test($this->plex);

    $status = $this->plex->fresh()->last_status;
    // A bad identifier is no failed test: the version answered, the state is ok, there is no class.
    expect($status['state'])->toBe('ok')->and($status['error_class'])->toBeNull()
        ->and(($this->stored)())->toBeNull();
});

it('keeps the stored machine identifier when a later test fails or answers 401', function (string $failure) {
    DB::table('connections')->where('id', $this->plex->id)->update(['machine_identifier' => plexMachineId(1)]);
    match ($failure) {
        '401' => Http::fake(['*' => Http::response('', 401)]),
        'down' => Http::fake(fn () => Http::failedConnection('cURL error 7: Failed to connect')),
        '502' => Http::fake(['*' => Http::response('', 502)]),
        'no identifier' => Http::fake(['*' => Http::response(['MediaContainer' => ['version' => '1.41.2.9200']], 200)]),
    };

    app(ConnectionTester::class)->test($this->plex);
    // The same through record(), which the readers of the catalogue use for a 401.
    app(ConnectionTester::class)->record($this->plex->fresh(), ProbeResult::unauthorized('reauth_required'));

    expect(($this->stored)())->toBe(plexMachineId(1));
})->with(['401', 'down', '502', 'no identifier']);

it('keeps the machine identifier out of last_status, toArray and the test endpoint answer', function () {
    Http::fake(['*' => Http::response(plexRootBody('1.41.2.9200', plexMachineId(2)), 200)]);

    $result = app(ConnectionTester::class)->test($this->plex);
    $answer = $this->actingAs($this->operator)->postJson('/api/v1/app/connections/plex-a/test', [], ['X-Requested-With' => 'tesserarr'])->assertOk()->getContent();
    $draft = $this->actingAs($this->operator)->postJson('/api/v1/app/connections/test', ['kind' => 'plex', 'slug' => 'plex-a', 'base_url' => $this->plex->base_url, 'api_key' => 'typed-fixture-key'], ['X-Requested-With' => 'tesserarr'])->assertOk()->getContent();

    expect(json_encode($result->toArray()))->not->toContain(plexMachineId(2))
        ->and(json_encode(DB::table('connections')->where('id', $this->plex->id)->value('last_status')))->not->toContain(plexMachineId(2))
        ->and($answer)->not->toContain(plexMachineId(2))
        ->and($draft)->not->toContain(plexMachineId(2))
        ->and(json_encode($this->plex->fresh()->toArray()))->not->toContain(plexMachineId(2));
});

it('adopts a written machine identifier into the model of the same call', function () {
    Http::fake(['*' => Http::response(plexRootBody('1.41.2.9200', plexMachineId(3)), 200)]);
    $held = Connection::query()->findOrFail($this->plex->id);

    app(ConnectionTester::class)->test($held);

    // The answer of the call that wrote it does not show the old value.
    expect($held->machine_identifier)->toBe(plexMachineId(3))->and($held->isDirty())->toBeFalse();
});

it('keeps the machine identifier empty when the address changes during a running test', function () {
    Http::fake(function () {
        // Somebody moves the connection to another server while the old one is being asked.
        DB::table('connections')->where('id', $this->plex->id)->update(['base_url' => 'https://plex-new.example.invalid:32400']);

        return Http::response(plexRootBody('1.41.2.9200', plexMachineId(4)), 200);
    });

    app(ConnectionTester::class)->test($this->plex);

    // The result belongs to the old address: neither the status nor the identifier of the old server is taken over.
    expect(($this->stored)())->toBeNull()
        ->and(DB::table('connections')->where('id', $this->plex->id)->value('last_status'))->toBeNull();
});

it('never sets the machine identifier from a request', function () {
    Http::fake(['*' => Http::response(plexRootBody('1.41.2.9200', plexMachineId(5)), 200)]);
    $other = plexMachineId(9);

    $this->actingAs($this->operator)->post('/admin/connections', ['kind' => 'plex', 'slug' => 'plex-b', 'name' => 'Plex B', 'base_url' => 'https://plex-b.example.invalid:32400', 'api_key' => 'typed-fixture-key', 'machine_identifier' => $other])
        ->assertSessionDoesntHaveErrors();
    $this->actingAs($this->operator)->put('/admin/connections/plex-a', ['name' => 'Plex A', 'slug' => 'plex-a', 'base_url' => $this->plex->base_url, 'machine_identifier' => $other])
        ->assertSessionDoesntHaveErrors();

    // What the first got is what the test read; what the request said is nowhere.
    expect(Connection::query()->where('slug', 'plex-b')->value('machine_identifier'))->toBe(plexMachineId(5))
        ->and(Connection::query()->where('machine_identifier', $other)->exists())->toBeFalse();
    // Not even the model takes it by mass assignment.
    $c = Connection::query()->create(['kind' => ConnectionKind::Plex, 'slug' => 'plex-c', 'name' => 'Plex C', 'base_url' => 'https://plex-c.example.invalid', 'machine_identifier' => $other]);
    expect($c->fresh()->machine_identifier)->toBeNull();
});

it('clears the machine identifier in the update that changes the address and reads it again with the next test', function () {
    DB::table('connections')->where('id', $this->plex->id)->update(['machine_identifier' => plexMachineId(1)]);
    // The test of the new address answers without an identifier: what is left is what the update itself did.
    $answer = ['MediaContainer' => ['version' => '1.41.2.9200']];
    Http::fake(function () use (&$answer) {
        return Http::response($answer, 200);
    });

    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ConnectionAddress))
        ->put('/admin/connections/plex-a', ['name' => 'Plex A', 'slug' => 'plex-a', 'base_url' => 'https://plex-new.example.invalid:32400', 'api_key' => 'typed-fixture-key'])
        ->assertSessionDoesntHaveErrors();

    expect(($this->stored)())->toBeNull();

    $answer = plexRootBody('1.41.2.9200', plexMachineId(6));
    app(ConnectionTester::class)->test($this->plex->fresh());

    expect(($this->stored)())->toBe(plexMachineId(6));
});

it('reads the identifier of the new server in the test that saves the new address', function () {
    DB::table('connections')->where('id', $this->plex->id)->update(['machine_identifier' => plexMachineId(1)]);
    Http::fake(['*' => Http::response(plexRootBody('1.41.2.9200', plexMachineId(7)), 200)]);

    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ConnectionAddress))
        ->put('/admin/connections/plex-a', ['name' => 'Plex A', 'slug' => 'plex-a', 'base_url' => 'https://plex-new.example.invalid:32400', 'api_key' => 'typed-fixture-key'])
        ->assertSessionDoesntHaveErrors();

    // One request: the draft test of the save, whose answer record() stores. Never an identifier of the old server.
    Http::assertSentCount(1);
    expect(($this->stored)())->toBe(plexMachineId(7));
});

it('keeps the machine identifier when only the name or the external address changes', function () {
    DB::table('connections')->where('id', $this->plex->id)->update(['machine_identifier' => plexMachineId(1)]);
    Http::fake(['*' => Http::response('', 503)]);

    $this->actingAs($this->operator)->put('/admin/connections/plex-a', ['name' => 'Plex Renamed', 'slug' => 'plex-a', 'base_url' => $this->plex->base_url, 'external_url' => 'https://plex.example.net', 'save_anyway' => true])
        ->assertSessionDoesntHaveErrors();

    expect(($this->stored)())->toBe(plexMachineId(1));
});

it('does not read an identifier for the kinds that have none', function () {
    Http::fake(['*' => Http::response(['version' => '4.0.11.2680', 'machineIdentifier' => plexMachineId(8)], 200)]);
    $sonarr = connectionOf(ConnectionKind::Sonarr);

    $result = app(ConnectionTester::class)->test($sonarr);

    expect($result->serverIdentity)->toBeNull()->and(DB::table('connections')->where('id', $sonarr->id)->value('machine_identifier'))->toBeNull();
});
