<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Broadcasting\ConnectionStatusChanged;
use App\Broadcasting\ConnectionTestProgress;
use App\Broadcasting\SatelliteJobFinished;
use App\Broadcasting\SatelliteStatusAnnouncer;
use App\Broadcasting\SatelliteStatusChanged;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\MediaShares\MediaShare;
use App\Models\User;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;
use App\Satellites\SatelliteRegistrar;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/*
| What the central instance announces (task 22): a satellite changes its state,
| a connection changes its state, a satellite job ends. A satellite never talks
| to the WebSocket: it calls the API, the central instance stores and then
| announces. Only ids and states travel; the page reloads what it shows.
*/

/** A satellite that sent its last heartbeat $secondsAgo seconds ago, with a token. */
function liveSatellite(int $secondsAgo, string $name = 'Cellar'): array
{
    $satellite = Satellite::query()->create(['name' => $name, 'version' => '0.1.0', 'protocol' => 1, 'capabilities' => ['probe'], 'roots' => ['tv'], 'last_seen_at' => now()->subSeconds($secondsAgo)]);

    return [$satellite, $satellite->createToken('satellite', ['satellite.execute'])->plainTextToken];
}

function liveBeat(): array
{
    return ['protocol' => 1, 'version' => '0.1.0', 'capabilities' => ['probe'], 'roots' => ['tv'], 'active_job_ids' => [], 'finished_job_ids' => []];
}

// --- satellites ---------------------------------------------------------------

it('broadcasts SatelliteStatusChanged when a heartbeat changes the status', function (int $silentFor, string $before) {
    Event::fake([SatelliteStatusChanged::class]);
    [$satellite, $plain] = liveSatellite($silentFor);

    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', liveBeat())->assertNoContent();

    Event::assertDispatchedTimes(SatelliteStatusChanged::class, 1);
    Event::assertDispatched(SatelliteStatusChanged::class, fn (SatelliteStatusChanged $e) => $e->satelliteId === $satellite->id && $e->state === 'online');
    expect($before)->not->toBe('online');
})->with([
    'stale to online' => [120, 'stale'],
    'offline to online' => [3600, 'offline'],
]);

it('broadcasts the first heartbeat of a satellite that never reported', function () {
    Event::fake([SatelliteStatusChanged::class]);
    $issued = app(SatelliteRegistrar::class)->register(Actor::cli('test'), 'Garage');

    $this->withToken($issued->plainTextToken)->postJson('/api/v1/satellite/heartbeat', liveBeat())->assertNoContent();

    Event::assertDispatched(SatelliteStatusChanged::class, fn (SatelliteStatusChanged $e) => $e->satelliteId === $issued->satellite->id && $e->state === 'online');
});

it('does not broadcast when the status stays', function () {
    Event::fake([SatelliteStatusChanged::class]);
    [, $plain] = liveSatellite(10);

    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', liveBeat())->assertNoContent();
    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', liveBeat())->assertNoContent();

    Event::assertNotDispatched(SatelliteStatusChanged::class);
});

it('announces registering and revoking a satellite', function () {
    Event::fake([SatelliteStatusChanged::class]);

    $issued = app(SatelliteRegistrar::class)->register(Actor::cli('test'), 'Garage');
    Event::assertDispatched(SatelliteStatusChanged::class, fn (SatelliteStatusChanged $e) => $e->satelliteId === $issued->satellite->id && $e->state === 'waiting');

    app(SatelliteRegistrar::class)->revoke(Actor::cli('test'), $issued->satellite);
    Event::assertDispatched(SatelliteStatusChanged::class, fn (SatelliteStatusChanged $e) => $e->satelliteId === $issued->satellite->id && $e->state === 'revoked');
});

it('announces a satellite that went silent, once, from the sweep', function () {
    Event::fake([SatelliteStatusChanged::class]);
    [$satellite] = liveSatellite(10);
    $sweep = fn () => app(SatelliteStatusAnnouncer::class)->sweep();

    // The first look only learns the state: nothing changed yet.
    $sweep();
    Event::assertNotDispatched(SatelliteStatusChanged::class);

    $satellite->forceFill(['last_seen_at' => now()->subSeconds(120)])->save();
    $sweep();
    $sweep();

    Event::assertDispatchedTimes(SatelliteStatusChanged::class, 1);
    Event::assertDispatched(SatelliteStatusChanged::class, fn (SatelliteStatusChanged $e) => $e->state === 'stale');

    $satellite->forceFill(['last_seen_at' => now()->subSeconds(900)])->save();
    $sweep();
    Event::assertDispatchedTimes(SatelliteStatusChanged::class, 2);
});

it('does not announce a state twice when a heartbeat and the sweep both see it', function () {
    Event::fake([SatelliteStatusChanged::class]);
    [$satellite, $plain] = liveSatellite(10);
    app(SatelliteStatusAnnouncer::class)->sweep();
    $satellite->forceFill(['last_seen_at' => now()->subSeconds(120)])->save();
    app(SatelliteStatusAnnouncer::class)->sweep();   // stale: announced
    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', liveBeat())->assertNoContent();   // online: announced
    app(SatelliteStatusAnnouncer::class)->sweep();   // online again: nothing new

    Event::assertDispatchedTimes(SatelliteStatusChanged::class, 2);
});

it('ignores a revoked satellite in the sweep', function () {
    Event::fake([SatelliteStatusChanged::class]);
    $satellite = Satellite::query()->forceCreate(['name' => 'Old', 'revoked_at' => now(), 'last_seen_at' => now()->subDay()]);
    Cache::forget('live.satellite-state.'.$satellite->id);

    app(SatelliteStatusAnnouncer::class)->sweep();
    app(SatelliteStatusAnnouncer::class)->sweep();

    Event::assertNotDispatched(SatelliteStatusChanged::class);
});

it('broadcasts SatelliteJobFinished when a satellite reports a result', function () {
    Event::fake([SatelliteJobFinished::class]);
    [$satellite, $plain] = liveSatellite(5);
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->assertOk();

    $this->withToken($plain)->postJson("/api/v1/satellite/jobs/{$job->id}/result", ['status' => 'done', 'result' => ['state' => 'ok']])->assertSuccessful();

    Event::assertDispatchedTimes(SatelliteJobFinished::class, 1);
    Event::assertDispatched(SatelliteJobFinished::class, fn (SatelliteJobFinished $e) => $e->satelliteId === $satellite->id && $e->jobId === $job->id && $e->type === 'probe' && $e->status === 'done');
});

it('broadcasts SatelliteJobFinished when a job expires', function () {
    Event::fake([SatelliteJobFinished::class]);
    [$satellite] = liveSatellite(5);
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);

    app(SatelliteJobs::class)->expire($job);

    Event::assertDispatched(SatelliteJobFinished::class, fn (SatelliteJobFinished $e) => $e->jobId === $job->id && $e->status === JobStatus::Expired->value);
});

// --- connections --------------------------------------------------------------

it('broadcasts ConnectionStatusChanged when a test changes the state', function () {
    Event::fake([ConnectionStatusChanged::class]);
    $connection = connectionOf(ConnectionKind::Sonarr);
    Http::fake(['*' => Http::sequence()
        ->push(versionBody(ConnectionKind::Sonarr, '4.0.1'), 200)
        ->push(['message' => 'Unauthorized'], 401)]);

    app(ConnectionTester::class)->test($connection);
    Event::assertDispatched(ConnectionStatusChanged::class, fn (ConnectionStatusChanged $e) => $e->connectionId === $connection->id && $e->state === 'ok');

    app(ConnectionTester::class)->test($connection->fresh());
    Event::assertDispatched(ConnectionStatusChanged::class, fn (ConnectionStatusChanged $e) => $e->connectionId === $connection->id && $e->state === 'unauthorized');
    Event::assertDispatchedTimes(ConnectionStatusChanged::class, 2);
});

it('does not broadcast when a test leaves the state as it was', function () {
    Event::fake([ConnectionStatusChanged::class]);
    $connection = connectionOf(ConnectionKind::Sonarr);
    Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.1'), 200)]);

    app(ConnectionTester::class)->test($connection);
    app(ConnectionTester::class)->test($connection->fresh());
    app(ConnectionTester::class)->test($connection->fresh());

    // Only the first test is news.
    Event::assertDispatchedTimes(ConnectionStatusChanged::class, 1);
});

// --- what travels -------------------------------------------------------------

it('puts no path or secret into broadcast payloads', function () {
    $secrets = ['/mnt/media/private-tv', 'fixture-marker-alpha', 'cellar-host.example.invalid', 'Folder Name Marker'];
    $satellite = Satellite::query()->create(['name' => 'cellar-host.example.invalid', 'capabilities' => ['probe'], 'roots' => ['/mnt/media/private-tv'], 'version' => '0.1.0', 'last_seen_at' => now()]);
    MediaShare::query()->create(['name' => 'Folder Name Marker', 'site_type' => 'satellite', 'satellite_id' => $satellite->id, 'root_name' => 'tv']);
    $connection = connectionOf(ConnectionKind::Sonarr, ['base_url' => 'http://cellar-host.example.invalid:8989']);
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, ['base_url' => 'http://cellar-host.example.invalid:8989']);

    $events = [
        new SatelliteStatusChanged($satellite->id, 'online'),
        new ConnectionStatusChanged($connection->id, 'ok'),
        new SatelliteJobFinished($satellite->id, $job->id, $job->type->value, 'done'),
    ];

    $expected = [
        SatelliteStatusChanged::class => ['satellite_id', 'state'],
        ConnectionStatusChanged::class => ['connection_id', 'state'],
        SatelliteJobFinished::class => ['satellite_id', 'job_id', 'type', 'status'],
    ];
    foreach ($events as $event) {
        $payload = $event->broadcastWith();
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        expect(array_keys($payload))->toBe($expected[$event::class], $event::class);
        foreach ($secrets as $secret) {
            expect($json)->not->toContain($secret);
        }
        // Everything in it is an id, a state or a type: numbers and short words.
        foreach ($payload as $value) {
            expect(is_int($value) || (is_string($value) && preg_match('/^[a-z_]{1,24}$/', $value) === 1))->toBeTrue($event::class);
        }
    }
});

it('announces on private channels only, after the commit, through the queue', function () {
    $events = [
        // The status page shows the satellites to `status.view`, so a change is also announced on its channel.
        [new SatelliteStatusChanged(1, 'online'), ['private-satellites', 'private-status'], 'satellite.status.changed'],
        [new SatelliteJobFinished(1, 2, 'probe', 'done'), ['private-satellites'], 'satellite.job.finished'],
        [new ConnectionStatusChanged(1, 'ok'), ['private-status'], 'connection.status.changed'],
    ];

    foreach ($events as [$event, $names, $name]) {
        $channels = $event->broadcastOn();

        expect($event)->toBeInstanceOf(ShouldBroadcast::class)->toBeInstanceOf(ShouldDispatchAfterCommit::class)
            ->and($channels)->toHaveCount(count($names))
            ->and(array_map(fn ($channel) => $channel::class, $channels))->each->toBe(PrivateChannel::class)
            ->and(array_map(fn (PrivateChannel $channel) => $channel->name, $channels))->toBe($names)
            ->and($event->broadcastAs())->toBe($name);
    }
});

it('announces the progress of "Test all" through the queue, on the private status channel, with two numbers', function () {
    $event = new ConnectionTestProgress(1, 4);
    $channels = $event->broadcastOn();

    expect($event)->toBeInstanceOf(ShouldBroadcast::class)->not->toBeInstanceOf(ShouldBroadcastNow::class)
        ->and($channels)->toHaveCount(1)->and($channels[0])->toBeInstanceOf(PrivateChannel::class)->and($channels[0]->name)->toBe('private-status')
        ->and($event->broadcastAs())->toBe('connection.test.progress')
        ->and($event->broadcastWith())->toBe(['done' => 1, 'total' => 4]);
});

it('hands the browser the public key of Reverb and never its secret', function () {
    config(['broadcasting.connections.reverb.key' => 'public-key-marker', 'broadcasting.connections.reverb.secret' => 'secret-marker-do-not-leak', 'broadcasting.default' => 'reverb']);
    $operator = User::factory()->operator()->create();

    $response = $this->withoutVite()->actingAs($operator)->get('/status')->assertOk();

    expect($response->getContent())->toContain('public-key-marker')->not->toContain('secret-marker-do-not-leak');
    $response->assertInertia(fn ($page) => $page->where('live.key', 'public-key-marker')->missing('live.secret'));
});

it('hands the browser no live configuration when broadcasting is off', function () {
    config(['broadcasting.default' => 'null']);
    $operator = User::factory()->operator()->create();

    $this->withoutVite()->actingAs($operator)->get('/status')->assertInertia(fn ($page) => $page->where('live', null));
});
