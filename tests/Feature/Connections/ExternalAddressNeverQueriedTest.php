<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\ArrReader;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Connections\Plex\PlexReader;
use App\Models\User;
use App\Satellites\JobStatus;
use App\Satellites\Satellite;
use App\Satellites\SatelliteDispatcher;
use App\Satellites\SatelliteJobs;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| The external address of a connection (task 22c) is where a person opens the service in the browser. Tesserarr
| never asks it and never sends a key to it: it is only the target of a link. The connection address is made
| unreachable here, the external one is set and would answer, and nothing may go to the external one.
*/

const EXTERNAL_MARKER_HOST = 'external-marker.example.invalid';

beforeEach(function () {
    $this->external = 'https://'.EXTERNAL_MARKER_HOST.'/open';
});

function nothingSentToExternal(): void
{
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), EXTERNAL_MARKER_HOST));
}

it('never queries the external address', function (ConnectionKind $kind) {
    // The address Tesserarr asks does not answer; the external one would, so a probe that took it would succeed.
    Http::fake(fn (Request $r) => str_contains($r->url(), EXTERNAL_MARKER_HOST)
        ? Http::response($kind === ConnectionKind::Plex ? plexRootBody() : versionBody($kind, '4.0.11'), 200)
        : Http::failedConnection('cURL error 7: Failed to connect'));
    $connection = connectionOf($kind, ['external_url' => $this->external]);

    $result = app(ConnectionTester::class)->test($connection);

    expect($result->state->value)->toBe('unreachable');
    nothingSentToExternal();
    Http::assertSentCount(1);
})->with(ConnectionKind::cases());

it('never queries the external address when the Plex reader or the arr reader ask', function () {
    // Both answer what a reader reads: an empty list of libraries, an empty list of tags.
    Http::fake(fn (Request $r) => str_contains($r->url(), '/library/sections') ? Http::response(['MediaContainer' => ['Directory' => []]], 200) : Http::response([], 200));
    $plex = connectionOf(ConnectionKind::Plex, ['external_url' => $this->external]);
    $sonarr = connectionOf(ConnectionKind::Sonarr, ['external_url' => $this->external]);

    app(PlexReader::class)->libraries($plex);
    app(ArrReader::class)->tags($sonarr);

    nothingSentToExternal();
    Http::assertSentCount(2);
});

it('never queries the external address when the typed values are tested before they are stored', function () {
    Http::fake(['*' => Http::response(['version' => '4.0.11.2680'], 200)]);
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->post('/admin/connections', ['kind' => 'sonarr', 'slug' => 'ext', 'name' => 'Ext', 'base_url' => 'http://ext.example.invalid:8989', 'api_key' => 'typed-fixture-key', 'external_url' => $this->external])
        ->assertSessionDoesntHaveErrors();
    $this->actingAs($operator)->postJson('/api/v1/app/connections/test', ['kind' => 'sonarr', 'slug' => 'ext', 'base_url' => 'http://ext.example.invalid:8989', 'api_key' => 'typed-fixture-key', 'external_url' => $this->external], ['X-Requested-With' => 'tesserarr'])->assertOk();

    nothingSentToExternal();
    Http::assertSentCount(2);
});

it('hands only the base address to a satellite job', function () {
    Http::fake();
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['probe', 'syncthing_check'], 'last_seen_at' => now()]);
    $connection = connectionOf(ConnectionKind::Syncthing, ['via_satellite_id' => $satellite->id, 'api_key' => null, 'base_url' => 'http://127.0.0.1:8384', 'external_url' => $this->external]);
    $jobs = app(SatelliteJobs::class);
    app()->instance(SatelliteDispatcher::class, new SatelliteDispatcher($jobs, function () use ($jobs, $satellite): void {
        $job = $jobs->claim($satellite);
        if ($job !== null) {
            $jobs->finish($satellite, $job->id, JobStatus::Done, ['state' => 'ok', 'version' => 'v2.1.7', 'latency_ms' => 12, 'error_class' => null]);
        }
    }));

    app(ConnectionTester::class)->test($connection);

    // The job names the address Tesserarr asks and nothing else: the satellite never learns the external one.
    expect($satellite->jobs()->sole()->payload)->toBe(['base_url' => 'http://127.0.0.1:8384']);
    nothingSentToExternal();
});
