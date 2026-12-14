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
use Illuminate\Support\Facades\DB;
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
    Http::fake(['plex-a.example.invalid*' => Http::response(versionBody(ConnectionKind::Plex, '1.41.2'), 200)]);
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
        ->and($answer->getContent())->not->toContain(FakePlex::TOKEN)
        ->and($this->plex->fresh()->api_key)->toBe(FakePlex::TOKEN)
        ->and($this->plex->fresh()->api_key_set_at)->not->toBeNull()
        ->and((string) DB::table('connections')->where('slug', 'plex-a')->value('api_key'))->not->toContain(FakePlex::TOKEN)
        ->and(json_encode(AuditEntry::query()->get()->toArray()))->not->toContain(FakePlex::TOKEN)
        ->and(AuditEntry::query()->where('action', AuditAction::ConnectionPlexLinked->value)->count())->toBe(1);
    // The new token is the one the server was asked with.
    Http::assertSent(fn ($request) => $request->hasHeader('X-Plex-Token', FakePlex::TOKEN));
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
    expect($this->plex->fresh()->api_key)->toBe(FakePlex::TOKEN);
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
