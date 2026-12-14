<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\Plex\FakePlex;

/*
| "Mit Plex anmelden" on a Plex connection (task 19): the PIN flow of plex.tv
| gives a token for the server; it is stored encrypted and never shown. A 401
| later asks for the sign-in again (`reauth_required`).
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    $this->plex = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-a', 'name' => 'Plex A', 'api_key' => null, 'base_url' => 'https://plex-a.example.invalid:32400']);
    fakePlex();
    // What /identity of the server answers can be changed by a test (the first matching stub wins, so one stub asks the test).
    $this->identityReply = fn () => Http::response(versionBody(ConnectionKind::Plex, '1.41.2'), 200);
    Http::fake(['plex-a.example.invalid*' => fn ($request) => str_ends_with($request->url(), '/identity')
        ? ($this->identityReply)()
        : Http::response(versionBody(ConnectionKind::Plex, '1.41.2'), 200)]);
});

function plexApi(string $method, string $path, array $body = [])
{
    return test()->actingAs(test()->operator)->withHeader('X-Requested-With', 'tesserarr')->json($method, '/api/v1/app/connections/plex-a/plex/pin'.$path, $body);
}

it('starts a pin and answers with the address of the approval page', function () {
    $answer = plexApi('POST', '')->assertOk();

    expect($answer->json('pin_id'))->toBeInt()
        ->and($answer->json('auth_url'))->toStartWith('https://app.plex.tv/auth#?')
        ->and($answer->json('expires_in'))->toBeInt()->toBeLessThanOrEqual(3600)
        ->and(fakePlex()->to('POST', '#/pins$#'))->toHaveCount(1);
});

it('stores a pin-obtained plex token encrypted and never returns it', function () {
    $pin = plexApi('POST', '')->json('pin_id');

    // Nobody has approved yet.
    plexApi('POST', "/{$pin}/poll")->assertOk()->assertJson(['linked' => false]);
    expect($this->plex->fresh()->api_key)->toBeNull();

    fakePlex()->approve();
    $answer = plexApi('POST', "/{$pin}/poll")->assertOk();

    expect($answer->json('linked'))->toBeTrue()
        ->and($answer->json('state'))->toBe('ok')
        ->and($answer->json('version'))->toBe('1.41.2')
        ->and($answer->getContent())->not->toContain(FakePlex::TOKEN)->not->toContain(FakePlex::SERVER_TOKEN)
        // The server's own token, not the account token, is what is kept.
        ->and($this->plex->fresh()->api_key)->toBe(FakePlex::SERVER_TOKEN)
        ->and($this->plex->fresh()->api_key_set_at)->not->toBeNull()
        ->and((string) DB::table('connections')->where('slug', 'plex-a')->value('api_key'))->not->toContain(FakePlex::SERVER_TOKEN)
        ->and(json_encode(AuditEntry::query()->get()->toArray()))->not->toContain(FakePlex::TOKEN)->not->toContain(FakePlex::SERVER_TOKEN)
        ->and(AuditEntry::query()->where('action', AuditAction::ConnectionPlexLinked->value)->count())->toBe(1);
    // The new token is the one the server was asked with, and the account token never went to the server.
    Http::assertSent(fn ($request) => $request->hasHeader('X-Plex-Token', FakePlex::SERVER_TOKEN));
    Http::assertNotSent(fn ($request) => $request->hasHeader('X-Plex-Token', FakePlex::TOKEN));
    // And the pin is used up.
    plexApi('POST', "/{$pin}/poll")->assertStatus(409);
});

it('clears reauth_required once the sign-in is done', function () {
    $this->plex->forceFill(['api_key' => 'stale', 'last_status' => ['state' => 'unauthorized', 'version' => null, 'latency_ms' => 3, 'error_class' => 'reauth_required', 'reauth_required' => true]])->save();
    $pin = plexApi('POST', '')->json('pin_id');
    fakePlex()->approve();

    plexApi('POST', "/{$pin}/poll")->assertOk();

    expect($this->plex->fresh()->reauthRequired())->toBeFalse();
});

it('refuses a pin that this browser did not start, or for another connection', function () {
    $pin = plexApi('POST', '')->json('pin_id');
    fakePlex()->approve();
    $other = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-b', 'name' => 'Plex B', 'api_key' => null, 'base_url' => 'https://plex-b.example.invalid:32400']);

    plexApi('POST', '/'.($pin + 1).'/poll')->assertStatus(409);
    $this->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')->postJson("/api/v1/app/connections/plex-b/plex/pin/{$pin}/poll")->assertStatus(409);

    expect($this->plex->fresh()->api_key)->toBeNull()->and($other->fresh()->api_key)->toBeNull();
});

it('lets a pin run out after the lifetime plex.tv reported', function () {
    fakePlex()->expiresIn = 60;
    $pin = plexApi('POST', '')->json('pin_id');
    fakePlex()->approve();
    $this->travel(61)->seconds();

    plexApi('POST', "/{$pin}/poll")->assertStatus(409);
    expect($this->plex->fresh()->api_key)->toBeNull();
});

it('offers the sign-in for plex connections only', function () {
    $sonarr = connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-x', 'name' => 'Sonarr X']);

    $this->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/connections/sonarr-x/plex/pin')->assertNotFound();
    $this->actingAs($this->operator)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/connections/none/plex/pin')->assertNotFound();
    expect(fakePlex()->requests)->toBe([]);
});

it('says plex.tv is not available without passing its answer on', function () {
    fakePlex()->unreachable = true;

    plexApi('POST', '')->assertStatus(502)->assertJson(['error' => 'plex_unavailable'])->assertJsonMissing(['message']);
});

it('needs connections.manage', function () {
    $viewer = accountWithCustomRole(Permission::ConnectionsView);

    $this->actingAs($viewer)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/connections/plex-a/plex/pin')->assertForbidden();
    expect(fakePlex()->requests)->toBe([]);
});

// Between the start of the PIN and the storing of its token the connection may be re-addressed, or get a key
// of its own. The fresh Plex token must not then be tested against, or stored for, what it was not issued for.
it('refuses the token when the address changed origin after the pin was started', function () {
    $pin = plexApi('POST', '')->json('pin_id');
    $this->plex->forceFill(['base_url' => 'https://attacker.example.invalid:32400'])->save();
    fakePlex()->approve();
    Http::fake(['*' => Http::response(versionBody(ConnectionKind::Plex, '1.41.2'), 200)]);

    plexApi('POST', "/{$pin}/poll")->assertStatus(409);

    expect($this->plex->fresh()->api_key)->toBeNull();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'attacker.example.invalid'));
});

it('refuses the token when a key was set after the pin was started', function () {
    $pin = plexApi('POST', '')->json('pin_id');
    $this->plex->forceFill(['api_key' => 'OTHER-KEY', 'api_key_set_at' => now()->addSecond()])->save();
    fakePlex()->approve();

    plexApi('POST', "/{$pin}/poll")->assertStatus(409);

    expect($this->plex->fresh()->api_key)->toBe('OTHER-KEY');
});

it('still stores the token when only the name changed in between', function () {
    $pin = plexApi('POST', '')->json('pin_id');
    $this->plex->forceFill(['name' => 'Renamed'])->save();
    fakePlex()->approve();

    plexApi('POST', "/{$pin}/poll")->assertOk()->assertJson(['linked' => true]);
    expect($this->plex->fresh()->api_key)->toBe(FakePlex::SERVER_TOKEN);
});

// The PIN signs in an account token. It is only ever sent to an address that is protected in transit.
it('refuses to start a pin for a plex connection that is not https, without asking plex.tv', function () {
    $this->plex->forceFill(['base_url' => 'http://plex-a.example.invalid:32400'])->save();

    plexApi('POST', '')->assertStatus(422)->assertJson(['error' => 'https_required']);

    expect(fakePlex()->to('POST', '#/pins$#'))->toHaveCount(0);
    Http::assertNothingSent();
});

it('refuses to poll a pin once the connection is no longer https', function () {
    $pin = plexApi('POST', '')->json('pin_id');
    $this->plex->forceFill(['base_url' => 'http://plex-a.example.invalid:32400'])->save();
    fakePlex()->approve();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422);

    expect($this->plex->fresh()->api_key)->toBeNull();
});

// The account token opens every server of the account. Only the token of the server behind this address is kept.
function linkPlex(): int
{
    $pin = plexApi('POST', '')->json('pin_id');
    fakePlex()->approve();

    return $pin;
}

it('asks the server for its identity without a token and plex.tv for the account servers with the account token only', function () {
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertOk();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'plex-a.example.invalid:32400/identity') && ! $request->hasHeader('X-Plex-Token'));
    $resources = fakePlex()->to('GET', '#/resources$#');
    expect($resources)->toHaveCount(1)
        ->and($resources[0]->getHeaderLine('X-Plex-Token'))->toBe(FakePlex::TOKEN)
        ->and($resources[0]->getUri()->getHost())->toBe('plex.tv')
        ->and($resources[0]->getUri()->getQuery())->toContain('includeHttps=1');
});

it('refuses a host whose machine identifier is not a server of the account, and sends it no token', function () {
    $this->identityReply = fn () => Http::response(['MediaContainer' => ['machineIdentifier' => 'foreign-machine', 'version' => '1.41.2']], 200);
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422)->assertJson(['error' => 'server_not_in_account']);

    expect($this->plex->fresh()->api_key)->toBeNull()
        ->and(AuditEntry::query()->where('action', AuditAction::ConnectionPlexLinked->value)->count())->toBe(0);
    Http::assertNotSent(fn ($request) => $request->hasHeader('X-Plex-Token'));
    // The pin is used up, nothing of it stays in the session.
    plexApi('POST', "/{$pin}/poll")->assertStatus(409);
});

it('refuses a matching server that carries no access token', function () {
    fakePlex()->resources = [['name' => 'Plex A', 'provides' => 'server', 'owned' => true, 'clientIdentifier' => FakePlex::MACHINE, 'connections' => fakePlex()->connections]];
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422);

    expect($this->plex->fresh()->api_key)->toBeNull();
});

it('refuses an identity answer that is not readable, without asking plex.tv for the account servers', function () {
    $this->identityReply = fn () => Http::response('<html>not plex</html>', 200);
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422);

    expect($this->plex->fresh()->api_key)->toBeNull()
        ->and(fakePlex()->to('GET', '#/resources$#'))->toHaveCount(0);
});

it('keeps the account token out of every answer, log line, audit entry and the session', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function ($event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context);
    });
    $pin = linkPlex();

    $answer = plexApi('POST', "/{$pin}/poll")->assertOk();

    expect($answer->getContent())->not->toContain(FakePlex::TOKEN)
        ->and(json_encode(AuditEntry::query()->get()->toArray()))->not->toContain(FakePlex::TOKEN)
        ->and(json_encode(session()->all()))->not->toContain(FakePlex::TOKEN)
        ->and(json_encode(DB::table('connections')->get()))->not->toContain(FakePlex::TOKEN);
    expect(implode("\n", $logged))->not->toContain(FakePlex::TOKEN)->not->toContain(FakePlex::SERVER_TOKEN);
});

it('keeps the account token out of the failure answers too', function () {
    $this->identityReply = fn () => Http::response(['MediaContainer' => ['machineIdentifier' => 'foreign-machine']], 200);
    $pin = linkPlex();

    $answer = plexApi('POST', "/{$pin}/poll");

    expect($answer->getContent())->not->toContain(FakePlex::TOKEN)->not->toContain(FakePlex::SERVER_TOKEN)
        ->and(json_encode(session()->all()))->not->toContain(FakePlex::TOKEN);
});

it('stores nothing when plex.tv fails on the account servers', function (int $status) {
    fakePlex()->resourcesStatus = $status;
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(502)->assertJson(['error' => 'plex_unavailable']);

    expect($this->plex->fresh()->api_key)->toBeNull();
})->with([400, 401, 429, 500, 503]);

it('stores nothing when plex.tv cannot be reached for the account servers', function () {
    fakePlex()->resourcesUnreachable = true;
    $pin = linkPlex();

    $answer = plexApi('POST', "/{$pin}/poll")->assertStatus(502);

    expect($this->plex->fresh()->api_key)->toBeNull()
        ->and($answer->getContent())->not->toContain('plex.tv');
});

it('stores nothing when the server does not answer for its identity', function (string $how) {
    $this->identityReply = $how === 'timeout'
        ? fn () => throw new ConnectionException('cURL error 28: timed out for plex-a.example.invalid')
        : fn () => Http::response('', (int) $how);
    $pin = linkPlex();

    $answer = plexApi('POST', "/{$pin}/poll");

    expect($answer->status())->toBeIn([422, 502])
        ->and($this->plex->fresh()->api_key)->toBeNull()
        ->and($answer->getContent())->not->toContain('plex-a.example.invalid')
        ->and(fakePlex()->to('GET', '#/resources$#'))->toHaveCount(0);
})->with(['timeout', '500', '404']);

// /identity needs no token and its machine identifier is public: a mirror can pass it on. The address is proven
// by what plex.tv holds for the server, which an administrator of the connection cannot change.
it('refuses an address that plex.tv does not hold for the server, even when the identity matches, and sends it no token', function () {
    fakePlex()->connections = [
        ['protocol' => 'https', 'address' => 'plex-real.example.invalid', 'port' => 32400, 'uri' => 'https://plex-real.example.invalid:32400', 'local' => false, 'relay' => false],
    ];
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422)->assertJson(['error' => 'server_not_in_account']);

    expect($this->plex->fresh()->api_key)->toBeNull()
        ->and(AuditEntry::query()->where('action', AuditAction::ConnectionPlexLinked->value)->count())->toBe(0);
    Http::assertNotSent(fn ($request) => $request->hasHeader('X-Plex-Token'));
    plexApi('POST', "/{$pin}/poll")->assertStatus(409);
});

it('refuses a server for which plex.tv holds no address at all', function () {
    fakePlex()->connections = [];
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422)->assertJson(['error' => 'server_not_in_account']);

    expect($this->plex->fresh()->api_key)->toBeNull();
});

it('accepts the address under which plex.tv holds the server, however the entry is written', function (array $entry, string $address) {
    fakePlex()->connections = [$entry];
    $this->plex->forceFill(['base_url' => $address])->save();
    Http::fake(['*' => fn ($request) => str_ends_with($request->url(), '/identity')
        ? Http::response(['MediaContainer' => ['machineIdentifier' => FakePlex::MACHINE]], 200)
        : Http::response(versionBody(ConnectionKind::Plex, '1.41.2'), 200)]);
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertOk()->assertJson(['linked' => true]);

    expect($this->plex->fresh()->api_key)->toBe(FakePlex::SERVER_TOKEN);
})->with([
    'plex.direct uri' => [['protocol' => 'https', 'address' => '192.0.2.5', 'port' => 32400, 'uri' => 'https://192-0-2-5.0123456789abcdef0123456789abcdef.plex.direct:32400', 'local' => true, 'relay' => false], 'https://192-0-2-5.0123456789abcdef0123456789abcdef.plex.direct:32400'],
    'custom address, default port' => [['protocol' => 'https', 'address' => 'plex.example.invalid', 'port' => 443, 'uri' => 'https://plex.example.invalid', 'local' => false, 'relay' => false], 'https://plex.example.invalid'],
    'address and port only' => [['protocol' => 'https', 'address' => 'plex-b.example.invalid', 'port' => 32400, 'local' => false, 'relay' => false], 'https://plex-b.example.invalid:32400'],
    'upper case host' => [['protocol' => 'https', 'address' => 'Plex-C.Example.invalid', 'port' => 32400, 'uri' => 'https://Plex-C.Example.invalid:32400', 'local' => false, 'relay' => false], 'https://plex-c.example.invalid:32400'],
]);

it('does not take a relay entry of plex.tv as the address of the server', function () {
    fakePlex()->connections = [
        ['protocol' => 'https', 'address' => 'plex-a.example.invalid', 'port' => 32400, 'uri' => 'https://plex-a.example.invalid:32400', 'local' => false, 'relay' => true],
    ];
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422);

    expect($this->plex->fresh()->api_key)->toBeNull();
});

it('does not take the scheme of another entry or another port of the host as the address', function (array $entry) {
    fakePlex()->connections = [$entry];
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422);

    expect($this->plex->fresh()->api_key)->toBeNull();
})->with([
    'other port' => [['protocol' => 'https', 'address' => 'plex-a.example.invalid', 'port' => 8443, 'uri' => 'https://plex-a.example.invalid:8443', 'local' => false, 'relay' => false]],
    'other scheme' => [['protocol' => 'http', 'address' => 'plex-a.example.invalid', 'port' => 32400, 'uri' => 'http://plex-a.example.invalid:32400', 'local' => false, 'relay' => false]],
    'host as a suffix' => [['protocol' => 'https', 'address' => 'x.plex-a.example.invalid', 'port' => 32400, 'uri' => 'https://x.plex-a.example.invalid:32400', 'local' => false, 'relay' => false]],
]);

// A server another account shares with the account is listed by plex.tv too, but its addresses are kept by the owner
// of that other account, not by the person who signs in. Only the servers of the signed-in account itself count.
it('refuses a server that another account shares with the account, even when plex.tv lists the address, and sends it no token', function (mixed $owned) {
    fakePlex()->resources = [
        ['name' => 'Plex A', 'provides' => 'server', 'owned' => $owned, 'clientIdentifier' => FakePlex::MACHINE, 'accessToken' => FakePlex::SERVER_TOKEN, 'connections' => fakePlex()->connections],
    ];
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422)->assertJson(['error' => 'server_not_owned']);

    expect($this->plex->fresh()->api_key)->toBeNull()
        ->and(AuditEntry::query()->where('action', AuditAction::ConnectionPlexLinked->value)->count())->toBe(0);
    Http::assertNotSent(fn ($request) => $request->hasHeader('X-Plex-Token'));
    plexApi('POST', "/{$pin}/poll")->assertStatus(409);
})->with(['shared' => false, 'flag missing' => null, 'not a boolean' => 'true']);

it('accepts a server of the account that listed owned servers next to shared ones', function () {
    fakePlex()->resources = [
        ['name' => 'Shared', 'provides' => 'server', 'owned' => false, 'clientIdentifier' => 'shared-machine', 'accessToken' => 'synthetic-shared-token-3333', 'connections' => fakePlex()->connections],
        ['name' => 'Plex A', 'provides' => 'server', 'owned' => true, 'clientIdentifier' => FakePlex::MACHINE, 'accessToken' => FakePlex::SERVER_TOKEN, 'connections' => fakePlex()->connections],
    ];
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertOk()->assertJson(['linked' => true]);

    expect($this->plex->fresh()->api_key)->toBe(FakePlex::SERVER_TOKEN);
});

it('takes an address of plex.tv written without brackets for an IPv6 host as the bracketed address', function (array $entry, string $address) {
    fakePlex()->connections = [$entry];
    $this->plex->forceFill(['base_url' => $address])->save();
    Http::fake(['*' => fn ($request) => str_ends_with($request->url(), '/identity')
        ? Http::response(['MediaContainer' => ['machineIdentifier' => FakePlex::MACHINE]], 200)
        : Http::response(versionBody(ConnectionKind::Plex, '1.41.2'), 200)]);
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertOk()->assertJson(['linked' => true]);

    expect($this->plex->fresh()->api_key)->toBe(FakePlex::SERVER_TOKEN);
})->with([
    'address without brackets' => [['protocol' => 'https', 'address' => '2001:db8::1', 'port' => 32400, 'local' => false, 'relay' => false], 'https://[2001:db8::1]:32400'],
    'address with brackets' => [['protocol' => 'https', 'address' => '[2001:db8::1]', 'port' => 32400, 'local' => false, 'relay' => false], 'https://[2001:db8::1]:32400'],
    'upper case hex digits' => [['protocol' => 'https', 'address' => '2001:DB8::1', 'port' => 32400, 'local' => false, 'relay' => false], 'https://[2001:db8::1]:32400'],
]);

it('does not take another IPv6 host or port as the address of the server', function (array $entry) {
    fakePlex()->connections = [$entry];
    $this->plex->forceFill(['base_url' => 'https://[2001:db8::1]:32400'])->save();
    Http::fake(['*' => fn ($request) => str_ends_with($request->url(), '/identity')
        ? Http::response(['MediaContainer' => ['machineIdentifier' => FakePlex::MACHINE]], 200)
        : Http::response(versionBody(ConnectionKind::Plex, '1.41.2'), 200)]);
    $pin = linkPlex();

    plexApi('POST', "/{$pin}/poll")->assertStatus(422);

    expect($this->plex->fresh()->api_key)->toBeNull();
})->with([
    'other host' => [['protocol' => 'https', 'address' => '2001:db8::2', 'port' => 32400, 'local' => false, 'relay' => false]],
    'other port' => [['protocol' => 'https', 'address' => '2001:db8::1', 'port' => 8443, 'local' => false, 'relay' => false]],
    'not an address' => [['protocol' => 'https', 'address' => '2001:db8::1]:1@evil', 'port' => 32400, 'local' => false, 'relay' => false]],
]);
