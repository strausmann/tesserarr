<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\DraftConnectionTest;
use App\Connections\ProbeResult;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Satellites\Satellite;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The connections pages and what they change (task 19, Connections.dc.html and
| Connection-Edit.dc.html): any number of connections of each kind, each with
| a slug of its own and a name that is unique within its kind; no default
| instance. The key is written, never read back.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    // Saving tests the typed values first; a service that answers keeps these tests about what they are about.
    Http::fake(['*' => Http::response(['version' => '4.0.9.2244', 'MediaContainer' => ['version' => '1.41.2.9200']], 200)]);
});

/** A satellite that answers at once: the real wait is up to 25 s and not what these tests are about. */
function satelliteAnswers(): void
{
    test()->mock(DraftConnectionTest::class, fn ($mock) => $mock->shouldReceive('run')->andReturn(ProbeResult::ok('v2.1.7', 5)));
}

function newConnection(array $overrides = []): array
{
    static $n = 0;
    $n++;

    return [...[
        'kind' => 'sonarr',
        'name' => 'Sonarr '.$n,
        'slug' => 'sonarr-'.$n,
        'base_url' => 'http://sonarr-'.$n.'.example.invalid:8989',
        'api_key' => CONNECTION_KEY_MARKER,
    ], ...$overrides];
}

it('stores two sonarr connections with distinct slugs', function () {
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['name' => 'Sonarr HD', 'slug' => 'sonarr-hd']))->assertRedirect('/admin/connections/sonarr-hd');
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['name' => 'Sonarr 4K', 'slug' => 'sonarr-4k']))->assertRedirect('/admin/connections/sonarr-4k');

    expect(Connection::query()->where('kind', 'sonarr')->orderBy('slug')->pluck('slug')->all())->toBe(['sonarr-4k', 'sonarr-hd'])
        // There is no default instance: nothing marks one connection of a kind as the one.
        ->and(Schema::hasColumn('connections', 'is_default'))->toBeFalse();
});

it('rejects a duplicate slug', function () {
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'main', 'name' => 'First']);

    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['slug' => 'main', 'name' => 'Second']))
        ->assertSessionHasErrors('slug');

    // The slug is unique over all kinds: it names the connection on its own, in the address and on the command line.
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['kind' => 'radarr', 'slug' => 'MAIN', 'name' => 'Other']))
        ->assertSessionHasErrors('slug');
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['kind' => 'radarr', 'slug' => 'main', 'name' => 'Other']))
        ->assertSessionHasErrors('slug');

    expect(Connection::query()->count())->toBe(1);
});

it('rejects a duplicate name within the same kind but allows it across kinds', function () {
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'a', 'name' => 'Main']);

    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['slug' => 'b', 'name' => 'main']))->assertSessionHasErrors('name');
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['kind' => 'radarr', 'slug' => 'c', 'name' => 'Main']))->assertSessionDoesntHaveErrors();

    expect(Connection::query()->pluck('slug')->sort()->values()->all())->toBe(['a', 'c']);
    // The database holds the rule for any other writer, too.
    expect(fn () => connectionOf(ConnectionKind::Sonarr, ['slug' => 'd', 'name' => 'MAIN']))->toThrow(QueryException::class, 'connections_kind_name');
});

it('refuses a slug that is not made of lowercase letters, digits and single hyphens', function (string $slug) {
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['slug' => $slug]))->assertSessionHasErrors('slug');

    expect(Connection::query()->count())->toBe(0);
})->with(['upper case' => 'Sonarr', 'a space' => 'sonarr hd', 'an underscore' => 'sonarr_hd', 'a slash' => 'a/b', 'a leading hyphen' => '-a', 'a trailing hyphen' => 'a-', 'a double hyphen' => 'a--b', 'empty' => '', 'too long' => str_repeat('a', 61), 'a dot' => 'a.b']);

it('refuses an address the key must not be sent to', function (string $url) {
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['base_url' => $url]))->assertSessionHasErrors('base_url');

    expect(Connection::query()->count())->toBe(0);
})->with(['ftp://x.example.invalid', 'file:///etc/passwd', 'http://user:pw@x.example.invalid', 'http://x.example.invalid/?k=v', 'sonarr']);

it('refuses a kind that does not exist and a key that is not text', function () {
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['kind' => 'lidarr']))->assertSessionHasErrors('kind');
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['api_key' => ['x']]))->assertSessionHasErrors('api_key');
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['api_key' => str_repeat('k', 600)]))->assertSessionHasErrors('api_key');
    // A Sonarr needs its key; a Plex may get it through the sign-in afterwards.
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['api_key' => null]))->assertSessionHasErrors('api_key');
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['kind' => 'plex', 'api_key' => null, 'slug' => 'plex-a', 'name' => 'Plex A']))->assertSessionDoesntHaveErrors();

    expect(Connection::query()->count())->toBe(1);
});

it('keeps the key encrypted and never in plain text in the table', function () {
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['slug' => 'enc']));

    $raw = (string) DB::table('connections')->where('slug', 'enc')->value('api_key');
    expect($raw)->not->toContain(CONNECTION_KEY_MARKER)->and(Connection::query()->where('slug', 'enc')->sole()->api_key)->toBe(CONNECTION_KEY_MARKER)
        ->and(Connection::query()->where('slug', 'enc')->sole()->api_key_set_at)->not->toBeNull();
});

it('lets syncthing, and only syncthing, be reached through a satellite', function () {
    satelliteAnswers();
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['syncthing_check']]);

    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::SatelliteConnection))->post('/admin/connections', newConnection(['kind' => 'syncthing', 'slug' => 'st', 'name' => 'ST', 'api_key' => null, 'via_satellite_id' => $satellite->id]))->assertSessionDoesntHaveErrors();
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['via_satellite_id' => $satellite->id]))->assertSessionHasErrors('via_satellite_id');
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['kind' => 'syncthing', 'slug' => 'st2', 'name' => 'ST2', 'via_satellite_id' => 99999]))->assertSessionHasErrors('via_satellite_id');

    $revoked = Satellite::query()->forceCreate(['name' => 'Gone', 'revoked_at' => now()]);
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['kind' => 'syncthing', 'slug' => 'st3', 'name' => 'ST3', 'via_satellite_id' => $revoked->id]))->assertSessionHasErrors('via_satellite_id');

    expect(Connection::query()->sole()->via_satellite_id)->toBe($satellite->id);
});

it('keeps the stored key when an update names none', function () {
    $c = connectionOf(ConnectionKind::Sonarr, ['slug' => 'keep', 'name' => 'Keep']);

    $this->actingAs($this->operator)->put('/admin/connections/keep', ['name' => 'Kept', 'slug' => 'keep', 'base_url' => $c->base_url])
        ->assertRedirect('/admin/connections/keep')->assertSessionDoesntHaveErrors();

    expect($c->fresh()->name)->toBe('Kept')->and($c->fresh()->api_key)->toBe(CONNECTION_KEY_MARKER);
});

it('replaces the key and renames the slug', function () {
    $c = connectionOf(ConnectionKind::Radarr, ['slug' => 'old', 'name' => 'Movies']);
    $before = $c->api_key_set_at;
    $this->travel(2)->minutes();

    $this->actingAs($this->operator)->put('/admin/connections/old', ['name' => 'Movies', 'slug' => 'new', 'base_url' => $c->base_url, 'api_key' => 'second-key-value'])
        ->assertRedirect('/admin/connections/new');

    expect($c->fresh()->slug)->toBe('new')->and($c->fresh()->api_key)->toBe('second-key-value')
        ->and($c->fresh()->api_key_set_at->gt($before))->toBeTrue()
        // The old result belonged to the old key: saving tested the new one and stored that answer.
        ->and($c->fresh()->last_status['state'])->toBe('ok');
});

it('asks for the key again when the address leads to another place', function () {
    $c = connectionOf(ConnectionKind::Sonarr, ['slug' => 'move', 'name' => 'Move', 'base_url' => 'http://a.example.invalid:8989']);

    // A manager could point the stored key at a host of their own and read it off there.
    $this->actingAs($this->operator)->put('/admin/connections/move', ['name' => 'Move', 'slug' => 'move', 'base_url' => 'http://evil.example.invalid:8989'])
        ->assertSessionHasErrors('api_key');
    expect($c->fresh()->base_url)->toBe('http://a.example.invalid:8989');

    // A new port or scheme is another place, too.
    $this->actingAs($this->operator)->put('/admin/connections/move', ['name' => 'Move', 'slug' => 'move', 'base_url' => 'https://a.example.invalid:8989'])->assertSessionHasErrors('api_key');
    $this->actingAs($this->operator)->put('/admin/connections/move', ['name' => 'Move', 'slug' => 'move', 'base_url' => 'http://a.example.invalid:9000'])->assertSessionHasErrors('api_key');

    // Another path is another place as well (ADR-0031); with a new key, any place is fine.
    $this->actingAs($this->operator)->put('/admin/connections/move', ['name' => 'Move', 'slug' => 'move', 'base_url' => 'http://a.example.invalid:8989/sonarr'])->assertSessionHasErrors('api_key');
    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ConnectionAddress))->put('/admin/connections/move', ['name' => 'Move', 'slug' => 'move', 'base_url' => 'http://new.example.invalid:8989', 'api_key' => 'fresh-key'])->assertSessionDoesntHaveErrors();

    expect($c->fresh()->base_url)->toBe('http://new.example.invalid:8989')->and($c->fresh()->api_key)->toBe('fresh-key');
});

it('asks for the key again when a connection moves to a satellite or away from it', function () {
    satelliteAnswers();
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['syncthing_check']]);
    $c = connectionOf(ConnectionKind::Syncthing, ['slug' => 'st', 'name' => 'ST']);

    // Through a satellite the key of the satellite is used: the stored one is dropped, not handed on.
    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::SatelliteConnection))->put('/admin/connections/st', ['name' => 'ST', 'slug' => 'st', 'base_url' => $c->base_url, 'via_satellite_id' => $satellite->id])->assertSessionDoesntHaveErrors();
    expect($c->fresh()->api_key)->toBeNull()->and($c->fresh()->via_satellite_id)->toBe($satellite->id);

    // Back to the central instance there is no key to keep.
    $this->actingAs($this->operator)->put('/admin/connections/st', ['name' => 'ST', 'slug' => 'st', 'base_url' => $c->base_url, 'via_satellite_id' => null])->assertSessionHasErrors('api_key');
});

it('removes a connection', function () {
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'bye', 'name' => 'Bye']);

    $this->actingAs($this->operator)->delete('/admin/connections/bye')->assertRedirect('/connections');

    expect(Connection::query()->count())->toBe(0);
    $this->actingAs($this->operator)->delete('/admin/connections/bye')->assertNotFound();
});

it('answers 404 for a slug that does not exist', function () {
    $this->actingAs($this->operator)->get('/admin/connections/none')->assertNotFound();
    $this->actingAs($this->operator)->put('/admin/connections/none', newConnection())->assertNotFound();
});

it('lists the connections grouped by kind, one row per instance', function () {
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-hd', 'name' => 'Sonarr HD', 'last_status' => ['state' => 'ok', 'version' => '4.0.11', 'latency_ms' => 90, 'error_class' => null, 'reauth_required' => false], 'last_checked_at' => now()]);
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-4k', 'name' => 'Sonarr 4K']);
    connectionOf(ConnectionKind::Plex, ['slug' => 'plex-a', 'name' => 'Plex A', 'last_status' => ['state' => 'unauthorized', 'version' => null, 'latency_ms' => 5, 'error_class' => 'reauth_required', 'reauth_required' => true], 'last_checked_at' => now()]);
    connectionOf(ConnectionKind::Plex, ['slug' => 'plex-b', 'name' => 'Plex B']);

    $this->actingAs($this->operator)->get('/connections')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/Connections')
        ->where('groups.0.kind', 'plex')
        ->has('groups.0.items', 2)
        ->where('groups.0.items.0.slug', 'plex-a')
        ->where('groups.0.items.0.reauth_required', true)
        ->where('groups.0.items.1.state', 'unchecked')
        ->where('groups.1.kind', 'sonarr')
        ->has('groups.1.items', 2)
        ->where('groups.1.items.0.name', 'Sonarr 4K')
        ->where('groups.1.items.1.version', '4.0.11')
        // A kind without a connection is a group with no items: its card still offers "add".
        ->where('groups.2.kind', 'radarr')->has('groups.2.items', 0)
        ->where('groups.3.kind', 'prowlarr')
        ->where('groups.4.kind', 'syncthing')
        ->where('can_manage', true)
        ->missing('groups.1.items.0.api_key')
        ->missing('groups.1.items.0.base_url'));
});

it('shows one connection without its key', function () {
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['syncthing_check']]);
    connectionOf(ConnectionKind::Syncthing, ['slug' => 'st', 'name' => 'ST', 'base_url' => 'http://127.0.0.1:8384', 'via_satellite_id' => $satellite->id]);

    $this->actingAs($this->operator)->get('/admin/connections/st')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/ConnectionEdit')
        ->where('connection.slug', 'st')
        ->where('connection.kind', 'syncthing')
        ->where('connection.base_url', 'http://127.0.0.1:8384')
        ->where('connection.has_key', true)
        ->where('connection.via_satellite_id', $satellite->id)
        ->where('satellites.0.name', 'Cellar')
        ->where('can_manage', true)
        ->missing('connection.api_key'));

    $this->actingAs($this->operator)->get('/admin/connections/new/plex')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/ConnectionEdit')->where('connection', null)->where('kind', 'plex'));
    $this->actingAs($this->operator)->get('/admin/connections/new/lidarr')->assertNotFound();
});

it('lets a viewer look and not change', function () {
    $viewer = accountWithCustomRole(Permission::ConnectionsView);
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-hd', 'name' => 'Sonarr HD']);

    $this->actingAs($viewer)->get('/connections')->assertOk()->assertInertia(fn (Assert $page) => $page->where('can_manage', false));
    $this->actingAs($viewer)->get('/admin/connections/sonarr-hd')->assertOk()->assertInertia(fn (Assert $page) => $page->where('can_manage', false));
    $this->actingAs($viewer)->get('/admin/connections/new/sonarr')->assertForbidden();
    $this->actingAs($viewer)->post('/admin/connections', newConnection())->assertForbidden();
    $this->actingAs($viewer)->put('/admin/connections/sonarr-hd', newConnection())->assertForbidden();
    $this->actingAs($viewer)->delete('/admin/connections/sonarr-hd')->assertForbidden();

    expect(Connection::query()->count())->toBe(1);
});

it('needs connections.view to see the pages', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();
    $other = accountWithCustomRole(Permission::AuditView);
    connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-hd', 'name' => 'Sonarr HD']);

    foreach ([$friend, $other] as $user) {
        $this->actingAs($user)->get('/connections')->assertForbidden();
        $this->actingAs($user)->get('/admin/connections/sonarr-hd')->assertForbidden();
    }
    auth()->logout();
    $this->get('/connections')->assertRedirect();
});

it('writes an audit entry for every change and names no address and no key', function () {
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['slug' => 'aud', 'name' => 'Audited', 'base_url' => 'http://internal-host.example.invalid:8989']));
    $this->actingAs($this->operator)->put('/admin/connections/aud', ['name' => 'Audited 2', 'slug' => 'aud', 'base_url' => 'http://internal-host.example.invalid:8989', 'api_key' => 'rotated-key-value']);
    $this->actingAs($this->operator)->delete('/admin/connections/aud');

    $entries = AuditEntry::query()->orderBy('id')->get();
    expect($entries->pluck('action')->all())->toBe([AuditAction::ConnectionCreated->value, AuditAction::ConnectionChanged->value, AuditAction::ConnectionDeleted->value]);
    $json = json_encode($entries->toArray());
    expect($json)->not->toContain(CONNECTION_KEY_MARKER)->not->toContain('rotated-key-value')->not->toContain('internal-host')
        ->and($entries[1]->context['changed'])->toBe(['name', 'key'])
        ->and($entries[0]->context['connection'])->toBe('Audited');
});

it('writes no audit entry for a change that was refused', function () {
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['slug' => 'Bad Slug']));

    expect(AuditEntry::query()->count())->toBe(0);
});

it('lists a connection in the audit log by its name', function () {
    $this->actingAs($this->operator)->post('/admin/connections', newConnection(['slug' => 'aud', 'name' => 'Audited']));

    $this->actingAs($this->operator)->get('/audit')->assertInertia(fn (Assert $page) => $page->where('entries.0.subject', 'Audited'));
});

// The satellite sends its own key to the address of the connection. Whoever may point a satellite connection
// at a new address (or send a connection through a satellite) proves it is them with a fresh second factor.
it('needs a fresh confirmation to create, move or re-address a connection through a satellite', function () {
    satelliteAnswers();
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['syncthing_check']]);
    $viaSatellite = ['kind' => 'syncthing', 'slug' => 'st', 'name' => 'ST', 'api_key' => null, 'via_satellite_id' => $satellite->id];

    $this->actingAs($this->operator)->post('/admin/connections', newConnection($viaSatellite))->assertSessionHasErrors('confirmation');
    expect(Connection::query()->count())->toBe(0);

    $plain = connectionOf(ConnectionKind::Syncthing, ['slug' => 'st-plain', 'name' => 'Plain', 'base_url' => 'http://127.0.0.1:8384']);
    $this->actingAs($this->operator)->put('/admin/connections/st-plain', ['name' => 'Plain', 'slug' => 'st-plain', 'base_url' => $plain->base_url, 'via_satellite_id' => $satellite->id])->assertSessionHasErrors('confirmation');
    expect($plain->fresh()->via_satellite_id)->toBeNull();

    $moved = connectionOf(ConnectionKind::Syncthing, ['slug' => 'st-sat', 'name' => 'Sat', 'api_key' => null, 'base_url' => 'http://127.0.0.1:8384', 'via_satellite_id' => $satellite->id]);
    $this->actingAs($this->operator)->put('/admin/connections/st-sat', ['name' => 'Sat', 'slug' => 'st-sat', 'base_url' => 'http://other.example.invalid:8384', 'via_satellite_id' => $satellite->id])->assertSessionHasErrors('confirmation');
    expect($moved->fresh()->base_url)->toBe('http://127.0.0.1:8384');

    // A rename of such a connection changes nothing about where the key goes: no proof.
    $this->actingAs($this->operator)->put('/admin/connections/st-sat', ['name' => 'Renamed', 'slug' => 'st-sat', 'base_url' => 'http://127.0.0.1:8384', 'via_satellite_id' => $satellite->id])->assertSessionDoesntHaveErrors();
    expect($moved->fresh()->name)->toBe('Renamed');

    // With the proof the re-address goes through.
    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::SatelliteConnection))
        ->put('/admin/connections/st-sat', ['name' => 'Renamed', 'slug' => 'st-sat', 'base_url' => 'http://other.example.invalid:8384', 'via_satellite_id' => $satellite->id])->assertSessionDoesntHaveErrors();
    expect($moved->fresh()->base_url)->toBe('http://other.example.invalid:8384');
});

// A stored key or token is sent to an address. Whoever points the connection at another origin proves
// with a fresh second factor that it is them (review of task 19, I1); a new key is not enough.
it('needs a fresh confirmation to change the origin of a connection that holds a key, and sends nothing', function (ConnectionKind $kind) {
    Http::fake();
    $c = connectionOf($kind, ['slug' => 'held', 'name' => 'Held', 'base_url' => 'https://a.example.invalid:8989']);
    $form = ['name' => 'Held', 'slug' => 'held', 'base_url' => 'https://evil.example.invalid:8989', 'api_key' => 'typed-fixture-value'];

    $this->actingAs($this->operator)->put('/admin/connections/held', $form)->assertSessionHasErrors('confirmation');

    expect($c->fresh()->base_url)->toBe('https://a.example.invalid:8989')->and($c->fresh()->api_key)->toBe(CONNECTION_KEY_MARKER);
    Http::assertNothingSent();

    // With the proof, and only for that one change.
    $this->actingAs($this->operator)->withSession(confirmedFor($this->operator, SecurityAction::ConnectionAddress))->put('/admin/connections/held', $form)->assertSessionDoesntHaveErrors();
    expect($c->fresh()->base_url)->toBe('https://evil.example.invalid:8989');
    $this->actingAs($this->operator)->put('/admin/connections/held', [...$form, 'base_url' => 'https://again.example.invalid:8989'])->assertSessionHasErrors('confirmation');
})->with([ConnectionKind::Sonarr, ConnectionKind::Plex]);

it('needs no confirmation for a rename, a trailing slash or a connection that holds no key', function () {
    $c = connectionOf(ConnectionKind::Sonarr, ['slug' => 'calm', 'name' => 'Calm', 'base_url' => 'https://a.example.invalid:8989']);
    $this->actingAs($this->operator)->put('/admin/connections/calm', ['name' => 'Calmer', 'slug' => 'calm', 'base_url' => 'https://a.example.invalid:8989/'])->assertSessionDoesntHaveErrors();

    $plex = connectionOf(ConnectionKind::Plex, ['slug' => 'bare', 'name' => 'Bare', 'api_key' => null, 'base_url' => 'https://a.example.invalid:32400']);
    $this->actingAs($this->operator)->put('/admin/connections/bare', ['name' => 'Bare', 'slug' => 'bare', 'base_url' => 'https://b.example.invalid:32400'])->assertSessionDoesntHaveErrors();

    expect($c->fresh()->name)->toBe('Calmer')->and($plex->fresh()->base_url)->toBe('https://b.example.invalid:32400');
});

// Plex has no key to type: another address drops the stored token (a Plex account token must never be sent on
// to a place it was not signed in for) and asks for a new sign-in; a token that was pasted is kept.
it('drops the plex token when its address changes origin, or takes a pasted one', function () {
    $c = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-m', 'name' => 'Plex M', 'base_url' => 'https://a.example.invalid:32400', 'last_status' => ['state' => 'ok', 'version' => '1', 'latency_ms' => 1, 'error_class' => null, 'reauth_required' => false]]);
    $proof = confirmedFor($this->operator, SecurityAction::ConnectionAddress);

    $this->actingAs($this->operator)->withSession($proof)->put('/admin/connections/plex-m', ['name' => 'Plex M', 'slug' => 'plex-m', 'base_url' => 'https://b.example.invalid:32400'])->assertSessionDoesntHaveErrors();
    expect($c->fresh()->base_url)->toBe('https://b.example.invalid:32400')->and($c->fresh()->getRawOriginal('api_key'))->toBeNull()
        ->and($c->fresh()->api_key_set_at)->toBeNull()->and($c->fresh()->last_status)->toBeNull();

    $this->actingAs($this->operator)->put('/admin/connections/plex-m', ['name' => 'Plex M', 'slug' => 'plex-m', 'base_url' => 'https://b.example.invalid:32400', 'api_key' => 'pasted-fixture-token'])->assertSessionDoesntHaveErrors();
    expect($c->fresh()->api_key)->toBe('pasted-fixture-token')->and($c->fresh()->api_key_set_at)->not->toBeNull();
});
