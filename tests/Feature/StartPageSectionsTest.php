<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Authorization\Permission;
use App\Connections\ConnectionKind;
use App\Invitations\InvitationService;
use App\MediaShares\MediaShare;
use App\Models\User;
use App\Satellites\Satellite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/*
| The operator's start page (task P12, Dashboard.dc.html): "Zustand", "Offene Einladungen" and "Zuletzt im Protokoll"
| show what the satellites, the invitations and the audit log hold, each section only to an account with its
| permission (the prop is absent otherwise, not empty), with a fixed number of queries.
*/

/** $count satellites, connections, open invitations and log entries; the invitations are issued by an operator of their own. */
function startPageData(int $count, string $tag = 'a'): void
{
    $issuer = User::factory()->operator()->create();
    for ($i = 0; $i < $count; $i++) {
        Satellite::query()->create(['name' => "Satellite $tag$i", 'version' => '0.1.0', 'protocol' => 1, 'last_seen_at' => now()->subSeconds($i * 200)]);
        connectionOf(ConnectionKind::Sonarr, ['slug' => "sonarr-$tag$i", 'name' => "Sonarr $tag$i", 'last_status' => ['state' => 'ok', 'version' => '4.0.11', 'latency_ms' => 90, 'error_class' => null, 'reauth_required' => false], 'last_checked_at' => now()]);
        app(InvitationService::class)->issue(Actor::user($issuer));
        app(AuditLogger::class)->record(AuditAction::UserLocked, Actor::cli('ops'), null, ['n' => $i]);
    }
}

it('shows the satellites, connections, open invitations and latest log entries that exist', function () {
    $operator = User::factory()->operator()->create();
    $satellite = Satellite::query()->create(['name' => 'Keller', 'version' => '0.1.0', 'protocol' => 1, 'last_seen_at' => now()]);
    Satellite::query()->create(['name' => 'Ferienhaus', 'last_seen_at' => now()->subMinutes(2)]);
    Satellite::query()->forceCreate(['name' => 'Alt', 'revoked_at' => now()]);
    connectionOf(ConnectionKind::Radarr, ['slug' => 'radarr', 'name' => 'Radarr', 'last_status' => ['state' => 'unreachable', 'version' => null, 'latency_ms' => null, 'error_class' => 'timeout', 'reauth_required' => false], 'last_checked_at' => now()]);
    connectionOf(ConnectionKind::Syncthing, ['slug' => 'syncthing-keller', 'name' => 'Syncthing Keller', 'via_satellite_id' => $satellite->id]);
    app(InvitationService::class)->issue(Actor::user($operator));
    app(InvitationService::class)->issue(Actor::user($operator));
    app(AuditLogger::class)->record(AuditAction::RoleCreated, Actor::user($operator));

    $this->actingAs($operator)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        ->has('health.satellites', 2)
        ->where('health.satellites.0.name', 'Ferienhaus')->where('health.satellites.0.state', 'stale')
        ->where('health.satellites.1.name', 'Keller')->where('health.satellites.1.state', 'online')
        ->has('health.connections', 2)
        ->where('health.connections.0.name', 'Radarr')->where('health.connections.0.state', 'unreachable')->where('health.connections.0.error_class', 'timeout')
        ->where('health.connections.1.via_satellite', 'Keller')
        ->where('invitations.total', 2)->has('invitations.items', 2)->where('invitations.can_open', true)
        ->has('audit', 3)->where('audit.0.action', AuditAction::RoleCreated->value)->where('audit.0.who', $operator->shownName())
        ->missing('audit.0.context'));
});

it('shows empty sections, not missing ones, when there is nothing yet', function () {
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->has('health.satellites', 0)->has('health.connections', 0)
        ->where('invitations.total', 0)->has('invitations.items', 0)
        ->has('audit', 0));
});

it('lists at most five invitations and five log entries and says how many invitations there are', function () {
    $operator = User::factory()->operator()->create();
    startPageData(7);

    $this->actingAs($operator)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('invitations.total', 7)->has('invitations.items', 5)
        ->has('audit', 5));
});

it('delivers a section only to an account with its permission', function (array $permissions, array $present) {
    $account = accountWithCustomRole(...$permissions);
    startPageData(1);

    $this->actingAs($account)->get(route('dashboard'))->assertOk()->assertInertia(function (Assert $page) use ($present) {
        foreach (['health', 'invitations', 'audit'] as $section) {
            in_array($section, $present, true) ? $page->has($section) : $page->missing($section);
        }
    });
})->with([
    'status only' => [[Permission::StatusView], ['health']],
    'audit only' => [[Permission::AuditView], ['audit']],
    'invitations only' => [[Permission::InvitationsCreate], ['invitations']],
    'revoking is enough for the invitations' => [[Permission::InvitationsRevoke, Permission::UsersView], ['invitations']],
    'all three' => [[Permission::StatusView, Permission::AuditView, Permission::InvitationsCreate], ['health', 'invitations', 'audit']],
]);

it('hands no name or count of a section to an account without its permission', function () {
    $account = accountWithCustomRole(Permission::AuditView);
    startPageData(2);
    $satellite = 'Satellite a0';

    $body = $this->actingAs($account)->get(route('dashboard'))->assertOk()->getContent();

    expect($body)->not->toContain($satellite)->not->toContain('Sonarr a0')->not->toContain('"invitations"')->not->toContain('"health"');
});

it('names the open invitations link only for an account that may open the users page', function () {
    $account = accountWithCustomRole(Permission::InvitationsCreate);
    startPageData(1);

    $this->actingAs($account)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('invitations.can_open', false));
});

it('shows names, never an address, in the latest log entries', function () {
    $operator = User::factory()->operator()->create(['email' => 'secret-owner@example.invalid']);
    app(AuditLogger::class)->record(AuditAction::UserLocked, Actor::user($operator), $operator);

    $body = $this->actingAs($operator)->get(route('dashboard'))->assertOk()->getContent();

    expect($body)->not->toContain('secret-owner@example.invalid');
});

it('asks the database the same number of questions for one row of each kind and for many', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('dashboard'))->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $operator = User::factory()->operator()->create();
    $this->actingAs($operator);
    startPageData(1);
    $one = $count();

    startPageData(8, 'b');
    $many = $count();

    expect($many)->toBe($one);
});

it('keeps the guests and the friends out', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertRedirect(route('home'));
});

it('sends no media share of a satellite to the start page, to anybody', function () {
    $operator = User::factory()->operator()->create();
    $keller = Satellite::query()->create(['name' => 'Keller', 'last_seen_at' => now()]);
    MediaShare::query()->create(['name' => 'GEHEIME-FREIGABE', 'site_type' => 'satellite', 'satellite_id' => $keller->id, 'root_name' => 'tv']);

    $this->actingAs($operator)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->has('health.satellites.0')->missing('health.satellites.0.shares'));
    expect($this->actingAs($operator)->get('/dashboard')->getContent())->not->toContain('GEHEIME-FREIGABE');
});
