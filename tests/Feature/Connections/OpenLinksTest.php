<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditEntry;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
| The link "Open" of a connection (task 22c, Connections-Open, Status-Open, Connection-Edit-External): the
| external address, shown in the list, on the edit page and on the status page, and only to somebody who may see
| connections. A Plex without an address of its own opens Plex Web.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
    Http::fake(['*' => Http::response(['version' => '4.0.9.2244', 'MediaContainer' => ['version' => '1.41.2.9200']], 200)]);
    $this->sonarr = connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-hd', 'name' => 'Sonarr HD', 'external_url' => 'https://sonarr.example.net']);
    $this->radarr = connectionOf(ConnectionKind::Radarr, ['slug' => 'radarr', 'name' => 'Radarr']);
    $this->plex = connectionOf(ConnectionKind::Plex, ['slug' => 'plex-a', 'name' => 'Plex A']);
});

/** The `open_url` of the row of $slug in the groups of the connection list. */
function listedOpenUrl(array $groups, string $slug): mixed
{
    foreach ($groups as $group) {
        foreach ($group['items'] as $item) {
            if ($item['slug'] === $slug) {
                return $item['open_url'];
            }
        }
    }

    return 'row not found';
}

/** The `open_url` of the row of $slug on the status page. */
function statusOpenUrl(array $rows, string $slug): mixed
{
    foreach ($rows as $row) {
        if ($row['slug'] === $slug) {
            return $row['open_url'];
        }
    }

    return 'row not found';
}

it('shows the open link on the list, the edit page and the status page only with connections.view', function () {
    $groups = $this->actingAs($this->operator)->get('/connections')->assertOk()->inertiaProps('groups');
    $detail = $this->actingAs($this->operator)->get('/admin/connections/sonarr-hd')->assertOk()->inertiaProps('connection');
    $status = $this->actingAs($this->operator)->get('/status')->assertOk()->inertiaProps();

    expect(listedOpenUrl($groups, 'sonarr-hd'))->toBe('https://sonarr.example.net')
        ->and($detail['open_url'])->toBe('https://sonarr.example.net')
        ->and($detail['external_url'])->toBe('https://sonarr.example.net')
        ->and(statusOpenUrl($status['connections'], 'sonarr-hd'))->toBe('https://sonarr.example.net')
        ->and($status['can_open'])->toBeTrue();
});

it('does not show the status page link with status.view alone', function () {
    $watcher = userWithPermissions(['status.view']);

    $status = $this->actingAs($watcher)->get('/status')->assertOk()->inertiaProps();

    expect($status['can_open'])->toBeFalse()
        ->and(statusOpenUrl($status['connections'], 'sonarr-hd'))->toBeNull()
        // Not even the opening page of Plex Web: no link at all for this viewer.
        ->and(statusOpenUrl($status['connections'], 'plex-a'))->toBeNull()
        ->and(json_encode($status))->not->toContain('sonarr.example.net');
});

it('shows the status page link with status.view and connections.view', function () {
    $both = userWithPermissions(['status.view', 'connections.view']);

    $status = $this->actingAs($both)->get('/status')->assertOk()->inertiaProps();

    expect($status['can_open'])->toBeTrue()
        ->and(statusOpenUrl($status['connections'], 'sonarr-hd'))->toBe('https://sonarr.example.net');
});

it('shows "no external address" when none is stored', function () {
    $groups = $this->actingAs($this->operator)->get('/connections')->assertOk()->inertiaProps('groups');
    $detail = $this->actingAs($this->operator)->get('/admin/connections/radarr')->assertOk()->inertiaProps('connection');

    // No link, no empty one: null, and the page says "no external address stored" (resources/js/pages/admin/connections.test.ts).
    expect(listedOpenUrl($groups, 'radarr'))->toBeNull()
        ->and($detail['open_url'])->toBeNull()
        ->and($detail['external_url'])->toBeNull();
});

it('opens plex without a field at app.plex.tv', function () {
    $groups = $this->actingAs($this->operator)->get('/connections')->assertOk()->inertiaProps('groups');
    $detail = $this->actingAs($this->operator)->get('/admin/connections/plex-a')->assertOk()->inertiaProps('connection');

    expect(listedOpenUrl($groups, 'plex-a'))->toBe('https://app.plex.tv/desktop/')
        // The field itself stays empty: the opening page is a way out, not a stored value.
        ->and($detail['external_url'])->toBeNull();

    $this->plex->forceFill(['external_url' => 'https://plex.example.net/web'])->save();
    $groups = $this->actingAs($this->operator)->get('/connections')->inertiaProps('groups');
    expect(listedOpenUrl($groups, 'plex-a'))->toBe('https://plex.example.net/web');
});

it('never gives a stored address that is not an address', function () {
    // It got into the table by another way than the form.
    DB::table('connections')->where('id', $this->sonarr->id)->update(['external_url' => 'javascript:alert(1)']);

    $groups = $this->actingAs($this->operator)->get('/connections')->inertiaProps('groups');

    expect(listedOpenUrl($groups, 'sonarr-hd'))->toBeNull();
});

it('stores the cleaned external address of a new and a changed connection', function () {
    $this->actingAs($this->operator)->post('/admin/connections', ['kind' => 'radarr', 'slug' => 'radarr-4k', 'name' => 'Radarr 4K', 'base_url' => 'http://radarr-4k.example.invalid:7878', 'api_key' => 'typed-fixture-key', 'external_url' => '  HTTPS://Radarr.Example.NET/  '])
        ->assertSessionDoesntHaveErrors();
    expect(Connection::query()->where('slug', 'radarr-4k')->value('external_url'))->toBe('https://radarr.example.net');

    $this->actingAs($this->operator)->put('/admin/connections/radarr-4k', ['name' => 'Radarr 4K', 'slug' => 'radarr-4k', 'base_url' => 'http://radarr-4k.example.invalid:7878', 'external_url' => 'https://radarr.example.net/app?view=grid'])
        ->assertSessionDoesntHaveErrors();
    expect(Connection::query()->where('slug', 'radarr-4k')->value('external_url'))->toBe('https://radarr.example.net/app?view=grid');

    // An empty field clears it; a request without the field leaves it alone.
    $this->actingAs($this->operator)->put('/admin/connections/radarr-4k', ['name' => 'Radarr 4K', 'slug' => 'radarr-4k', 'base_url' => 'http://radarr-4k.example.invalid:7878'])->assertSessionDoesntHaveErrors();
    expect(Connection::query()->where('slug', 'radarr-4k')->value('external_url'))->toBe('https://radarr.example.net/app?view=grid');
    $this->actingAs($this->operator)->put('/admin/connections/radarr-4k', ['name' => 'Radarr 4K', 'slug' => 'radarr-4k', 'base_url' => 'http://radarr-4k.example.invalid:7878', 'external_url' => ''])->assertSessionDoesntHaveErrors();
    expect(Connection::query()->where('slug', 'radarr-4k')->value('external_url'))->toBeNull();
});

it('refuses an external address that is not a plain link', function (string $given) {
    $this->actingAs($this->operator)->put('/admin/connections/radarr', ['name' => 'Radarr', 'slug' => 'radarr', 'base_url' => $this->radarr->base_url, 'external_url' => $given])
        ->assertSessionHasErrors('external_url');

    expect($this->radarr->fresh()->external_url)->toBeNull();
})->with([
    'javascript' => 'javascript:alert(1)',
    'credentials' => 'https://user:SECRET@radarr.example.net',
    'a backslash' => 'https://gut.example\\@boese.example',
    'a fragment' => 'https://radarr.example.net/#x',
    'ftp' => 'ftp://radarr.example.net',
]);

it('does not flash the typed external address into the session on a validation error', function () {
    $this->actingAs($this->operator)->put('/admin/connections/radarr', ['name' => 'Radarr', 'slug' => 'radarr', 'base_url' => $this->radarr->base_url, 'external_url' => 'https://user:SECRET-marker@radarr.example.net'])
        ->assertSessionHasErrors('external_url');

    expect(json_encode(session()->all()))->not->toContain('SECRET-marker');
});

it('names the change of the external address in the audit log, not its value', function () {
    $this->actingAs($this->operator)->put('/admin/connections/radarr', ['name' => 'Radarr', 'slug' => 'radarr', 'base_url' => $this->radarr->base_url, 'external_url' => 'https://radarr-audit-marker.example.net'])
        ->assertSessionDoesntHaveErrors();

    $entry = AuditEntry::query()->latest('id')->firstOrFail();
    expect($entry->context['changed'])->toBe(['external_url'])
        ->and(json_encode(AuditEntry::query()->get()->toArray()))->not->toContain('radarr-audit-marker');
});

it('keeps the external address out of the serialised model', function () {
    $c = connectionOf(ConnectionKind::Plex, ['external_url' => 'https://serial-marker.example.net', 'machine_identifier' => plexMachineId()]);

    expect($c->toArray())->not->toHaveKey('external_url')->not->toHaveKey('machine_identifier')
        ->and($c->toJson())->not->toContain('serial-marker')->not->toContain(plexMachineId())
        ->and(json_encode($c->fresh()))->not->toContain('serial-marker');
});
