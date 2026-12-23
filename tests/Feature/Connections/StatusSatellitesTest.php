<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Permission;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTestRun;
use App\MediaShares\MediaShare;
use App\Models\User;
use App\Satellites\Satellite;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The status page of task P12 (Status.dc.html): the satellites and the services of this instance, the progress of
| "Test all", and who may start it. The rows are the ones of the start page (StatusOverview), so there is one
| computation; a status viewer sees states and times, never a token, a root or a job.
*/

beforeEach(function () {
    config(['tesserarr.backup.dir' => sys_get_temp_dir().'/tesserarr-status-none-'.bin2hex(random_bytes(4))]);
});

it('lists the satellites that are not revoked with state, last report, version and media shares', function () {
    $operator = User::factory()->operator()->create();
    $keller = Satellite::query()->create(['name' => 'Keller', 'version' => '0.1.0', 'protocol' => 1, 'capabilities' => ['probe'], 'roots' => ['tv'], 'last_seen_at' => now()->subSeconds(3)]);
    Satellite::query()->create(['name' => 'Ferienhaus', 'last_seen_at' => now()->subMinutes(2)]);
    Satellite::query()->create(['name' => 'Altes NAS', 'last_seen_at' => now()->subDays(3)]);
    Satellite::query()->create(['name' => 'Neu']);
    Satellite::query()->forceCreate(['name' => 'Widerrufen', 'revoked_at' => now()]);
    MediaShare::query()->create(['name' => 'Serien', 'site_type' => 'satellite', 'satellite_id' => $keller->id, 'root_name' => 'tv']);

    $this->actingAs($operator)->get('/status')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('satellites', 4)
        ->where('satellites.0.name', 'Altes NAS')->where('satellites.0.state', 'offline')
        ->where('satellites.1.name', 'Ferienhaus')->where('satellites.1.state', 'stale')
        ->where('satellites.2.name', 'Keller')->where('satellites.2.state', 'online')->where('satellites.2.version', '0.1.0')->where('satellites.2.shares', ['Serien'])
        ->whereType('satellites.2.last_seen_at', 'string')
        ->where('satellites.3.name', 'Neu')->where('satellites.3.state', 'waiting')->where('satellites.3.last_seen_at', null));
});

it('hands a status viewer states and times only, never a token, a root, a capability or a job', function () {
    $viewer = accountWithCustomRole(Permission::StatusView);
    Satellite::query()->create(['name' => 'Keller', 'capabilities' => ['probe'], 'roots' => ['tv'], 'active_job_ids' => [4], 'last_seen_at' => now()]);

    $this->actingAs($viewer)->get('/status')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('satellites.0', fn (Assert $row) => $row->hasAll(['id', 'name', 'state', 'version', 'last_seen_at'])->missing('shares')->etc())
        ->missing('satellites.0.capabilities')->missing('satellites.0.roots')->missing('satellites.0.active_job_ids')
        ->missing('satellites.0.last_job')->missing('satellites.0.token_last_used_at'));
});

it('shows the Syncthing behind a satellite with the name of that satellite', function () {
    $operator = User::factory()->operator()->create();
    $keller = Satellite::query()->create(['name' => 'Keller', 'last_seen_at' => now()]);
    connectionOf(ConnectionKind::Syncthing, ['slug' => 'syncthing-keller', 'name' => 'Syncthing Keller', 'via_satellite_id' => $keller->id]);

    $this->actingAs($operator)->get('/status')->assertInertia(fn (Assert $page) => $page->where('connections.0.via_satellite', 'Keller'));
});

it('lets only somebody who may change connections start "Test all"', function () {
    $this->actingAs(User::factory()->operator()->create())->get('/status')->assertInertia(fn (Assert $page) => $page->where('can_test', true));
    $this->actingAs(accountWithCustomRole(Permission::StatusView))->get('/status')->assertInertia(fn (Assert $page) => $page->where('can_test', false));
});

it('offers the link to a satellite only to somebody who may manage satellites', function () {
    $this->actingAs(User::factory()->operator()->create())->get('/status')->assertInertia(fn (Assert $page) => $page->where('can_open_satellites', true));
    $this->actingAs(accountWithCustomRole(Permission::StatusView))->get('/status')->assertInertia(fn (Assert $page) => $page->where('can_open_satellites', false));
});

it('tells every viewer where a run of "Test all" is, and how the last one ended', function () {
    $viewer = accountWithCustomRole(Permission::StatusView);
    $this->actingAs($viewer)->get('/status')->assertInertia(fn (Assert $page) => $page->where('test_run', null)->where('test_result', null));

    $run = ConnectionTestRun::begin([1, 2, 3, 4, 5]);
    $this->actingAs($viewer)->get('/status')->assertInertia(fn (Assert $page) => $page->where('test_run', ['state' => 'waiting', 'total' => 5, 'done' => 0, 'current' => null, 'pending' => []]));

    ConnectionTestRun::step($run, 2, 'sonarr-hd');
    $this->actingAs($viewer)->get('/status')->assertInertia(fn (Assert $page) => $page->where('test_run', ['state' => 'running', 'total' => 5, 'done' => 2, 'current' => 'sonarr-hd', 'pending' => []]));

    ConnectionTestRun::finish($run, 'cancelled');
    $this->actingAs($viewer)->get('/status')->assertInertia(fn (Assert $page) => $page->where('test_run', null)->where('test_result', ['outcome' => 'cancelled', 'total' => 5, 'done' => 2]));
});

it('hands the names of the media shares to somebody who may manage shares, and neither key nor count to the others', function () {
    $keller = Satellite::query()->create(['name' => 'Keller', 'last_seen_at' => now()]);
    MediaShare::query()->create(['name' => 'GEHEIME-FREIGABE', 'site_type' => 'satellite', 'satellite_id' => $keller->id, 'root_name' => 'tv']);

    $this->actingAs(User::factory()->operator()->create())->get('/status')->assertInertia(fn (Assert $page) => $page->where('can_see_shares', true)->where('satellites.0.shares', ['GEHEIME-FREIGABE']));

    $viewer = accountWithCustomRole(Permission::StatusView);
    $this->actingAs($viewer)->get('/status')->assertInertia(fn (Assert $page) => $page->where('can_see_shares', false)->missing('satellites.0.shares'));
    // A partial reload of the satellites is asked the same question.
    $this->actingAs($viewer)->get('/status')->assertInertia(fn (Assert $page) => $page
        ->reloadOnly('satellites', fn (Assert $reload) => $reload->has('satellites.0')->missing('satellites.0.shares')));
    expect($this->actingAs($viewer)->get('/status')->getContent())->not->toContain('GEHEIME-FREIGABE');
});

it('keeps the page from an account without status.view', function () {
    $this->actingAs(accountWithCustomRole(Permission::AuditView))->get('/status')->assertForbidden();
});

it('asks the database the same number of questions for one row of each kind and for many', function () {
    $operator = User::factory()->operator()->create();
    $count = function () use ($operator): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($operator)->get('/status')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $seed = function (int $n, string $tag): void {
        for ($i = 0; $i < $n; $i++) {
            $satellite = Satellite::query()->create(['name' => "Sat $tag$i", 'last_seen_at' => now()]);
            MediaShare::query()->create(['name' => "Share $tag$i", 'site_type' => 'satellite', 'satellite_id' => $satellite->id, 'root_name' => 'tv']);
            connectionOf(ConnectionKind::Syncthing, ['slug' => "st-$tag$i", 'name' => "Syncthing $tag$i", 'via_satellite_id' => $satellite->id]);
        }
    };

    $seed(1, 'a');
    $one = $count();
    $seed(8, 'b');

    expect($count())->toBe($one);
});
