<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Satellites\Satellite;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
| Saving a connection tests the typed values first (Sonarr, Radarr, Prowlarr,
| Syncthing and Plex alike): a good answer is stored with the connection as its
| status, a bad one stops the save and says why, "save anyway" stores the
| connection with that bad status. A test of values that are not stored yet
| (the button of the form) asks the same way and writes nothing.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
});

function typedConnection(array $overrides = []): array
{
    return [...[
        'kind' => 'sonarr',
        'slug' => 'tested',
        'name' => 'Tested',
        'base_url' => 'http://tested.example.invalid:8989',
        'api_key' => 'typed-fixture-key',
    ], ...$overrides];
}

function serviceAnswers(): void
{
    Http::fake(['*' => Http::response(['version' => '4.0.11.2680', 'MediaContainer' => ['version' => '1.41.2.9200']], 200)]);
}

function serviceIsDown(): void
{
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect: Connection refused'));
}

it('stores a new connection with the answer of its first test', function (ConnectionKind $kind) {
    serviceAnswers();

    $this->actingAs($this->operator)->post('/admin/connections', typedConnection(['kind' => $kind->value]))
        ->assertSessionDoesntHaveErrors()->assertRedirect('/admin/connections/tested');

    $stored = Connection::query()->sole();
    expect($stored->last_status['state'])->toBe('ok')
        ->and($stored->last_status['version'])->toBeString()
        ->and($stored->last_checked_at)->not->toBeNull();
    Http::assertSentCount(1);
})->with(array_filter(ConnectionKind::cases(), fn (ConnectionKind $k) => $k !== ConnectionKind::Plex));

it('stores a changed connection with the answer for the new values', function () {
    serviceAnswers();
    $c = connectionOf(ConnectionKind::Sonarr, ['slug' => 'held', 'name' => 'Held', 'last_status' => ['state' => 'unreachable', 'error_class' => 'timeout']]);

    $this->actingAs($this->operator)->put('/admin/connections/held', ['name' => 'Held', 'slug' => 'held', 'base_url' => $c->base_url, 'api_key' => 'second-fixture-key'])
        ->assertSessionDoesntHaveErrors();

    expect($c->fresh()->last_status['state'])->toBe('ok');
    Http::assertSent(fn (Request $r) => $r->hasHeader('X-Api-Key', 'second-fixture-key'));
});

it('does not store a connection whose test failed, and says why', function (string $failure, string $class) {
    match ($failure) {
        'down' => serviceIsDown(),
        'key' => Http::fake(['*' => Http::response('', 401)]),
        'path' => Http::fake(['*' => Http::response('', 404)]),
    };

    $this->actingAs($this->operator)->post('/admin/connections', typedConnection())
        ->assertSessionHasErrors(['connection_test' => $class]);

    expect(Connection::query()->count())->toBe(0);
})->with([['down', 'refused'], ['key', 'unauthorized'], ['path', 'not_found']]);

it('leaves a stored connection as it was when the test of a change failed', function () {
    serviceIsDown();
    $c = connectionOf(ConnectionKind::Radarr, ['slug' => 'held', 'name' => 'Held', 'base_url' => 'http://old.example.invalid:7878']);

    $this->actingAs($this->operator)->put('/admin/connections/held', ['name' => 'Renamed', 'slug' => 'held', 'base_url' => 'http://old.example.invalid:7878'])
        ->assertSessionHasErrors(['connection_test' => 'refused']);

    expect($c->fresh()->name)->toBe('Held');
});

it('stores the connection anyway with the real failure as its status when asked to', function () {
    serviceIsDown();

    $this->actingAs($this->operator)->post('/admin/connections', typedConnection(['save_anyway' => true]))
        ->assertSessionDoesntHaveErrors()->assertRedirect('/admin/connections/tested');

    $status = Connection::query()->sole()->last_status;
    expect($status['state'])->toBe('unreachable')->and($status['error_class'])->toBe('refused');
});

it('stores a Plex without a token untested: it gets the token by signing in, which needs the stored connection', function () {
    Http::fake();

    $this->actingAs($this->operator)->post('/admin/connections', typedConnection(['kind' => 'plex', 'slug' => 'plex-home', 'name' => 'Plex Home', 'base_url' => 'https://plex.example.invalid:32400', 'api_key' => null]))
        ->assertSessionDoesntHaveErrors();

    expect(Connection::query()->sole()->last_status)->toBeNull();
    Http::assertNothingSent();
});

it('tests a pasted Plex token before it is stored', function () {
    serviceIsDown();

    $this->actingAs($this->operator)->post('/admin/connections', typedConnection(['kind' => 'plex', 'slug' => 'plex-home', 'name' => 'Plex Home', 'base_url' => 'https://plex.example.invalid:32400', 'api_key' => 'pasted-fixture-token']))
        ->assertSessionHasErrors(['connection_test' => 'refused']);

    expect(Connection::query()->count())->toBe(0);
});

// --- the button: values that are not stored yet ---------------------------------

function draftTest(array $body)
{
    return test()->actingAs(test()->operator)->postJson('/api/v1/app/connections/test', $body, ['X-Requested-With' => 'tesserarr']);
}

it('tests typed values and writes nothing', function () {
    serviceAnswers();
    $c = connectionOf(ConnectionKind::Sonarr, ['slug' => 'held']);
    $before = $c->fresh()->only(['last_status', 'last_checked_at', 'base_url']);

    $answer = draftTest(['kind' => 'sonarr', 'base_url' => 'http://other.example.invalid:8989', 'api_key' => 'typed-fixture-key'])->assertOk();

    expect($answer->json('state'))->toBe('ok')->and($answer->json('version'))->toBe('4.0.11.2680')
        ->and($c->fresh()->only(['last_status', 'last_checked_at', 'base_url']))->toBe($before)
        ->and(Connection::query()->count())->toBe(1);
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'http://other.example.invalid:8989/') && $r->hasHeader('X-Api-Key', 'typed-fixture-key'));
    // The server asked a host for this person: logged with the kind and the answer, never the address or the key.
    $entry = AuditEntry::query()->where('action', 'connection.test')->sole();
    expect($entry->context)->toMatchArray(['kind' => 'sonarr', 'state' => 'ok', 'unsaved' => true])
        ->and(json_encode($entry->context))->not->toContain('other.example')->not->toContain('typed-fixture-key');
});

it('uses the stored key when none is typed, for the origin it was stored for', function () {
    serviceAnswers();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'held', 'base_url' => 'http://held.example.invalid:8989']);

    $answer = draftTest(['kind' => 'sonarr', 'slug' => 'held', 'base_url' => 'http://held.example.invalid:8989/'])->assertOk();

    expect($answer->json('state'))->toBe('ok')->and($answer->getContent())->not->toContain(CONNECTION_KEY_MARKER);
    Http::assertSent(fn (Request $r) => $r->hasHeader('X-Api-Key', CONNECTION_KEY_MARKER));
});

it('never sends the stored key to another origin', function () {
    serviceAnswers();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'held', 'base_url' => 'http://held.example.invalid:8989']);

    $answer = draftTest(['kind' => 'sonarr', 'slug' => 'held', 'base_url' => 'http://evil.example.invalid:8989'])->assertOk();

    expect($answer->json('state'))->toBe('unauthorized')->and($answer->json('error_class'))->toBe('no_key');
    Http::assertNothingSent();
});

// ADR-0031: behind one reverse proxy, another path is another service.
it('never sends the stored key to another path of the same origin', function () {
    serviceAnswers();
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'held', 'base_url' => 'https://media.example.invalid/sonarr']);

    $answer = draftTest(['kind' => 'sonarr', 'slug' => 'held', 'base_url' => 'https://media.example.invalid/other'])->assertOk();

    expect($answer->json('error_class'))->toBe('no_key');
    Http::assertNothingSent();
});

it('asks for the key and a confirmation again when the path of a connection changes', function () {
    serviceAnswers();
    $c = connectionOf(ConnectionKind::Sonarr, ['slug' => 'held', 'name' => 'Held', 'base_url' => 'https://media.example.invalid/sonarr']);
    $form = ['name' => 'Held', 'slug' => 'held', 'base_url' => 'https://media.example.invalid/other'];

    $this->actingAs($this->operator)->put('/admin/connections/held', $form)->assertSessionHasErrors('api_key');
    $this->actingAs($this->operator)->put('/admin/connections/held', [...$form, 'api_key' => 'typed-fixture-key'])->assertSessionHasErrors('confirmation');
    expect($c->fresh()->base_url)->toBe('https://media.example.invalid/sonarr');
    Http::assertNothingSent();

    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ConnectionAddress))
        ->put('/admin/connections/held', [...$form, 'api_key' => 'typed-fixture-key'])->assertSessionDoesntHaveErrors();
    expect($c->fresh()->base_url)->toBe('https://media.example.invalid/other');
});

it('answers with the class of the failure and without the key', function () {
    serviceIsDown();

    $answer = draftTest(['kind' => 'radarr', 'base_url' => 'http://down.example.invalid:7878', 'api_key' => CONNECTION_KEY_MARKER])->assertOk();

    expect($answer->json('state'))->toBe('unreachable')->and($answer->json('error_class'))->toBe('refused')
        ->and($answer->getContent())->not->toContain(CONNECTION_KEY_MARKER);
});

it('refuses an address that is no address, and a satellite no one confirmed', function () {
    Http::fake();
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['syncthing_check']]);

    draftTest(['kind' => 'sonarr', 'base_url' => 'ftp://nope'])->assertStatus(422)->assertJsonValidationErrors('base_url');
    draftTest(['kind' => 'syncthing', 'base_url' => 'http://st.example.invalid:8384', 'via_satellite_id' => $satellite->id])->assertStatus(422)->assertJsonValidationErrors('confirmation');
    draftTest(['kind' => 'sonarr', 'base_url' => 'http://x.example.invalid:8989', 'api_key' => 'k', 'via_satellite_id' => $satellite->id])->assertStatus(422)->assertJsonValidationErrors('via_satellite_id');
    Http::assertNothingSent();
});

it('needs the right to manage connections, to test unsaved values and to save', function () {
    Http::fake();
    $viewer = userWithPermissions(['connections.view']);

    $this->actingAs($viewer)->postJson('/api/v1/app/connections/test', ['kind' => 'sonarr', 'base_url' => 'http://x.example.invalid:8989', 'api_key' => 'k'], ['X-Requested-With' => 'tesserarr'])->assertForbidden();
    $this->actingAs($viewer)->post('/admin/connections', typedConnection())->assertForbidden();

    Http::assertNothingSent();
    expect(Connection::query()->count())->toBe(0);
});

it('does not store a result for a key that was replaced while the test ran', function () {
    $c = connectionOf(ConnectionKind::Sonarr, ['slug' => 'held', 'name' => 'Held', 'last_status' => ['state' => 'unreachable', 'error_class' => 'timeout', 'version' => null, 'latency_ms' => null, 'reauth_required' => false]]);
    // Another request writes a new key while this save waits for its probe.
    Http::fake(function () use ($c) {
        DB::table('connections')->where('id', $c->id)->update(['api_key_set_at' => now()->addMinute()]);

        return Http::response(['version' => '4.0.11.2680'], 200);
    });

    $this->actingAs($this->operator)->put('/admin/connections/held', ['name' => 'Renamed', 'slug' => 'held', 'base_url' => $c->base_url])->assertSessionDoesntHaveErrors();

    $stored = $c->fresh();
    expect($stored->name)->toBe('Renamed')->and($stored->last_status['state'])->toBe('unreachable');
});

it('keeps the typed key on the page when the test stopped the save, so that "save anyway" sends it', function () {
    serviceIsDown();

    $this->actingAs($this->operator)->post('/admin/connections', typedConnection())->assertSessionHasErrors('connection_test');
    $this->actingAs($this->operator)->post('/admin/connections', typedConnection(['save_anyway' => true]))->assertSessionDoesntHaveErrors();

    expect(Connection::query()->sole()->api_key)->toBe('typed-fixture-key');
});
