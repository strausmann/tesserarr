<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Connections\ConnectionKind;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| Testing a connection: `tesserarr:connection:test {slug?} [--kind=] [--all]`
| (exit 0 only when every connection tested is ok) and the button of the
| detail page (POST /api/v1/app/connections/{slug}/test).
*/

beforeEach(function () {
    Http::fake([
        'sonarr-hd.example.invalid*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200),
        'sonarr-4k.example.invalid*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.1.2'), 200),
        'radarr.example.invalid*' => Http::response('', 401),
        '*' => Http::response('', 500),
    ]);
    $this->hd = connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-hd', 'name' => 'Sonarr HD', 'base_url' => 'http://sonarr-hd.example.invalid:8989']);
    $this->k4 = connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-4k', 'name' => 'Sonarr 4K', 'base_url' => 'http://sonarr-4k.example.invalid:8989']);
    $this->radarr = connectionOf(ConnectionKind::Radarr, ['slug' => 'radarr', 'name' => 'Radarr', 'base_url' => 'http://radarr.example.invalid:7878']);
});

function sentTo(string $host): int
{
    return Http::recorded(fn (Request $r) => str_contains($r->url(), $host))->count();
}

it('tests only the selected instance by slug', function () {
    $this->artisan('tesserarr:connection:test', ['slug' => 'sonarr-4k'])->expectsOutputToContain('Sonarr 4K')->expectsOutputToContain('4.1.2')->assertExitCode(0);

    expect(sentTo('sonarr-4k'))->toBe(1)->and(sentTo('sonarr-hd'))->toBe(0)->and(sentTo('radarr'))->toBe(0)
        ->and($this->k4->fresh()->last_status['state'])->toBe('ok')->and($this->hd->fresh()->last_status)->toBeNull();
});

it('tests every connection of a kind', function () {
    $this->artisan('tesserarr:connection:test', ['--kind' => 'sonarr'])->assertExitCode(0);

    expect(sentTo('sonarr-4k'))->toBe(1)->and(sentTo('sonarr-hd'))->toBe(1)->and(sentTo('radarr'))->toBe(0);
});

it('tests all connections and fails when one is not ok', function () {
    $this->artisan('tesserarr:connection:test', ['--all' => true])->expectsOutputToContain('unauthorized')->assertExitCode(1);

    expect(sentTo('sonarr-hd'))->toBe(1)->and(sentTo('radarr'))->toBe(1)->and($this->radarr->fresh()->last_status['state'])->toBe('unauthorized');
});

it('wants a slug, a kind or --all, and one of them', function (array $args) {
    $this->artisan('tesserarr:connection:test', $args)->assertExitCode(2);

    expect(Http::recorded()->count())->toBe(0);
})->with(['nothing' => [[]], 'slug and all' => [['slug' => 'radarr', '--all' => true]], 'slug and kind' => [['slug' => 'radarr', '--kind' => 'radarr']]]);

it('says so for a slug or a kind that does not exist', function () {
    $this->artisan('tesserarr:connection:test', ['slug' => 'nope'])->expectsOutputToContain('No connection with the slug "nope"')->assertExitCode(1);
    $this->artisan('tesserarr:connection:test', ['--kind' => 'lidarr'])->expectsOutputToContain('Unknown kind')->assertExitCode(2);
    $this->artisan('tesserarr:connection:test', ['--kind' => 'plex'])->expectsOutputToContain('No connection of the kind')->assertExitCode(1);
});

it('does not print what the terminal could misread', function () {
    $this->radarr->forceFill(['name' => "Radarr \e[31mred"])->save();

    $this->artisan('tesserarr:connection:test', ['slug' => 'radarr'])->doesntExpectOutputToContain("\e[31m")->assertExitCode(1);
});

it('logs a test of the console as an audit entry of the console', function () {
    $this->artisan('tesserarr:connection:test', ['slug' => 'sonarr-hd'])->assertExitCode(0);

    $entry = AuditEntry::query()->sole();
    expect($entry->action)->toBe(AuditAction::ConnectionTested->value)
        ->and($entry->actor_type)->toBe(Actor::CLI)
        ->and($entry->context)->toEqual(['connection' => 'Sonarr HD', 'kind' => 'sonarr', 'state' => 'ok']);
});

it('tests from the detail page and returns the result without the key', function () {
    $operator = User::factory()->operator()->create();

    $answer = $this->actingAs($operator)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/connections/sonarr-hd/test')->assertOk();

    expect($answer->json())->toMatchArray(['state' => 'ok', 'version' => '4.0.11', 'error_class' => null, 'reauth_required' => false])
        ->and($answer->json('latency_ms'))->toBeInt()
        ->and($answer->json('checked_at'))->toBeString()
        ->and($answer->getContent())->not->toContain(CONNECTION_KEY_MARKER)
        ->and(AuditEntry::query()->sole()->actor_id)->toBe($operator->id);
    $this->actingAs($operator)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/connections/none/test')->assertNotFound();
});

it('needs connections.manage to test from the page', function () {
    $viewer = accountWithCustomRole(Permission::ConnectionsView);

    $this->actingAs($viewer)->withHeader('X-Requested-With', 'tesserarr')->postJson('/api/v1/app/connections/sonarr-hd/test')->assertForbidden();
    expect(Http::recorded()->count())->toBe(0);
});
