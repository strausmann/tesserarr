<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Authorization\Permission;
use App\Connections\ConnectionKind;
use App\Connections\Probes\GuardedGet;
use App\Connections\Syncthing\SyncthingFolderReader;
use App\Models\User;
use App\Satellites\Agent\JobRunner;
use App\Satellites\Agent\LocalRoots;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteDispatcher;
use App\Satellites\SatelliteJobs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
| The folders of a Syncthing connection (P14, Connection-Edit-Syncthing.dc.html "Ordner auf dieser Instanz"): read-only,
| one request of its own, the key in no answer, an instance that does not answer said as such.
*/

const FOLDERS_URL = 'http://syncthing-folders.example.invalid:8384';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->withHeader('X-Requested-With', 'tesserarr');
    $this->operator = User::factory()->operator()->create();
    $this->connection = connectionOf(ConnectionKind::Syncthing, ['slug' => 'st', 'base_url' => FOLDERS_URL]);
});

function syncthingFake(array $status = []): void
{
    Http::fake([
        FOLDERS_URL.'/rest/config/folders' => Http::response([
            ['id' => 'abcd-1234', 'label' => 'Photos', 'type' => 'sendreceive', 'paused' => false, 'path' => '/data/secret-path'],
            ['id' => 'efgh-5678', 'label' => '', 'type' => 'receiveonly', 'paused' => false],
            ['id' => 'ijkl-9012', 'label' => 'Archive', 'type' => 'sendonly', 'paused' => true],
        ]),
        FOLDERS_URL.'/rest/db/status*' => function (Request $request) use ($status) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response($status[$query['folder']] ?? ['state' => 'idle', 'needBytes' => 0, 'pullErrors' => 0]);
        },
    ]);
}

it('lists the folders with their state, label fallback and problems, and sends the key in a header only', function () {
    syncthingFake(['efgh-5678' => ['state' => 'error', 'needBytes' => 2048, 'pullErrors' => 3]]);

    $answer = $this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->assertOk()->json();

    expect($answer['ok'])->toBeTrue()
        ->and($answer['partial'])->toBeFalse()
        ->and(array_column($answer['folders'], 'label'))->toBe(['Photos', 'efgh-5678', 'Archive'])
        ->and(array_column($answer['folders'], 'state'))->toBe(['idle', 'error', 'paused'])
        ->and(array_column($answer['folders'], 'problem'))->toBe([false, true, false])
        ->and($answer['folders'][1])->toMatchArray(['type' => 'receiveonly', 'need_bytes' => 2048, 'pull_errors' => 3])
        // The path of a folder on the instance is not passed on.
        ->and(json_encode($answer))->not->toContain('secret-path')->not->toContain(CONNECTION_KEY_MARKER);
    // EVERY request carries the key in the header and none in its address or body: the list and each status call.
    Http::assertSentCount(4);
    Http::assertNotSent(fn (Request $r) => ! $r->hasHeader('X-API-Key', CONNECTION_KEY_MARKER) || str_contains($r->url(), CONNECTION_KEY_MARKER) || str_contains($r->body(), CONNECTION_KEY_MARKER));
    // And nowhere else the key could surface: the log.
    expect(file_exists(storage_path('logs/laravel.log')) ? (string) file_get_contents(storage_path('logs/laravel.log')) : '')->not->toContain(CONNECTION_KEY_MARKER);
});

it('counts a folder with failed items as a problem although it says idle', function () {
    syncthingFake(['abcd-1234' => ['state' => 'idle', 'needBytes' => 10, 'pullErrors' => 1]]);

    $folders = $this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->json('folders');

    expect($folders[0]['state'])->toBe('idle')->and($folders[0]['problem'])->toBeTrue();
});

it('turns a state outside its vocabulary into unknown and waiting states into waiting', function () {
    syncthingFake(['abcd-1234' => ['state' => 'sync-waiting'], 'efgh-5678' => ['state' => '<script>alert(1)</script>']]);

    $folders = $this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->json('folders');

    expect($folders[0]['state'])->toBe('waiting')->and($folders[1]['state'])->toBe('unknown')
        ->and(json_encode($folders))->not->toContain('script');
});

it('says an unreachable instance as one class, never in the words of the transport', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to '.parse_url(FOLDERS_URL, PHP_URL_HOST).' port 8384: Connection refused'));

    $response = $this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->assertOk();

    expect($response->json())->toBe(['ok' => false, 'error_class' => 'refused'])
        ->and($response->getContent())->not->toContain('example.invalid');
});

it('says a key the instance refuses as unauthorized and a timeout as timeout', function (int|Throwable $reply, string $class) {
    Http::fake(fn () => $reply instanceof Throwable ? throw $reply : Http::response('UPSTREAM-MARKER', $reply));

    $answer = $this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->assertOk()->json();

    expect($answer)->toBe(['ok' => false, 'error_class' => $class]);
})->with([
    '401' => [401, 'unauthorized'],
    '403' => [403, 'forbidden'],
    '500' => [500, 'bad_status'],
    'timeout' => [new ConnectionException('cURL error 28: Operation timed out'), 'timeout'],
]);

it('rejects an answer that is not a list', function () {
    Http::fake(['*' => Http::response(['not' => 'a list'])]);

    expect($this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->json())->toBe(['ok' => false, 'error_class' => 'bad_response']);
});

it('stops asking for the status of the folders when the time budget is spent and says the list is partial', function () {
    syncthingFake();
    $times = [0.0, 0.0, 100.0, 100.0, 100.0];
    $reader = new SyncthingFolderReader(function () use (&$times): float {
        return array_shift($times) ?? 100.0;
    });

    $answer = $reader->read(FOLDERS_URL, 'k');

    expect($answer['ok'])->toBeTrue()
        ->and($answer['partial'])->toBeTrue()
        ->and(array_column($answer['folders'], 'state'))->toBe(['idle', 'unknown', 'paused']);
    // Only the list and the first folder were asked.
    Http::assertSentCount(2);
});

it('gives a status request what is left of the budget, never more than a request may take and never less than half a second', function (float $left, float $expected) {
    expect(GuardedGet::boundedTimeout($left))->toBe($expected);
})->with([
    'plenty' => [15.0, 10.0],
    'a little' => [3.2, 3.2],
    'almost nothing' => [0.01, 0.5],
]);

it('says the list is partial when the status of a folder could not be read', function () {
    Http::fake([
        FOLDERS_URL.'/rest/config/folders' => Http::response([['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']]),
        FOLDERS_URL.'/rest/db/status*' => Http::sequence()->push(['state' => 'idle'])->push('', 500),
    ]);

    $answer = $this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->json();

    expect($answer['partial'])->toBeTrue()->and(array_column($answer['folders'], 'state'))->toBe(['idle', 'unknown']);
});

it('keeps the answer inside what a satellite may send and says it is cut', function () {
    $many = array_map(fn (int $i) => ['id' => "folder-$i", 'label' => str_repeat('ä', 200)], range(0, 199));
    Http::fake([
        FOLDERS_URL.'/rest/config/folders' => Http::response($many),
        FOLDERS_URL.'/rest/db/status*' => Http::response(['state' => 'idle']),
    ]);

    $answer = (new SyncthingFolderReader)->read(FOLDERS_URL, 'k');

    expect($answer['ok'])->toBeTrue()
        ->and($answer['truncated'])->toBeTrue()
        ->and(strlen((string) json_encode($answer)))->toBeLessThan(262_144);
});

it('lists at most 200 folders and says so', function () {
    $many = array_map(fn (int $i) => ['id' => "f$i", 'label' => "F$i"], range(1, 205));
    Http::fake([
        FOLDERS_URL.'/rest/config/folders' => Http::response($many),
        FOLDERS_URL.'/rest/db/status*' => Http::response(['state' => 'idle']),
    ]);

    $answer = $this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->json();

    expect($answer['folders'])->toHaveCount(200)->and($answer['truncated'])->toBeTrue();
});

it('is for accounts that may see connections, and only for a Syncthing', function () {
    syncthingFake();
    $viewer = accountWithCustomRole(Permission::ConnectionsView);
    $other = accountWithCustomRole(Permission::StatusView);
    $friend = User::factory()->create();

    $this->actingAs($viewer)->getJson('/api/v1/app/connections/st/folders')->assertOk();
    $this->actingAs($other)->getJson('/api/v1/app/connections/st/folders')->assertForbidden();
    $this->actingAs($friend)->getJson('/api/v1/app/connections/st/folders')->assertForbidden();
    $sonarr = connectionOf(ConnectionKind::Sonarr, ['slug' => 'sonarr-x']);
    $this->actingAs($viewer)->getJson('/api/v1/app/connections/'.$sonarr->slug.'/folders')->assertNotFound();
});

it('reads the folders behind a satellite with a job that names the address only', function () {
    Http::fake();
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['syncthing_folders'], 'last_seen_at' => now()]);
    $this->connection->forceFill(['via_satellite_id' => $satellite->id, 'api_key' => null])->save();

    $jobs = app(SatelliteJobs::class);
    app()->instance(SatelliteDispatcher::class, new SatelliteDispatcher($jobs, function () use ($jobs, $satellite): void {
        $job = $jobs->claim($satellite);
        if ($job !== null) {
            $jobs->finish($satellite, $job->id, JobStatus::Done, [
                'ok' => true, 'partial' => false, 'truncated' => false,
                'folders' => [['id' => 'a', 'label' => 'A', 'type' => 'sendonly', 'paused' => false, 'state' => 'syncing', 'problem' => false, 'need_bytes' => 5, 'pull_errors' => 0, 'path' => '/leak']],
            ]);
        }
    }));

    $answer = $this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->assertOk()->json();

    $job = $satellite->jobs()->sole();
    expect($job->type)->toBe(JobType::SyncthingFolders)->and($job->payload)->toBe(['base_url' => FOLDERS_URL])
        ->and($answer['folders'][0]['state'])->toBe('syncing')
        // What a satellite sends is read into the fixed shape again.
        ->and($answer['folders'][0])->not->toHaveKey('path');
    Http::assertNothingSent();
});

it('says a satellite that does not answer or sends rubbish without its words', function (JobStatus $status, ?array $result, string $class) {
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['syncthing_folders'], 'last_seen_at' => now()]);
    $this->connection->forceFill(['via_satellite_id' => $satellite->id, 'api_key' => null])->save();
    $jobs = app(SatelliteJobs::class);
    // The wait loop calls this between two looks at the job: the satellite answers, or nobody does and the job expires.
    app()->instance(SatelliteDispatcher::class, new SatelliteDispatcher($jobs, function () use ($jobs, $satellite, $status, $result): void {
        if ($status === JobStatus::Expired) {
            $open = $satellite->jobs()->latest('id')->first();
            if ($open !== null) {
                $jobs->expire($open);
            }

            return;
        }
        $job = $jobs->claim($satellite);
        if ($job !== null) {
            $jobs->finish($satellite, $job->id, $status, $result);
        }
    }));

    $answer = $this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->assertOk()->json();

    expect($answer)->toBe(['ok' => false, 'error_class' => $class]);
})->with([
    'failed' => [JobStatus::Failed, ['error' => 'SATELLITE-MARKER'], 'satellite_failed'],
    'no answer in time' => [JobStatus::Expired, null, 'satellite_timeout'],
    'a state outside the vocabulary' => [JobStatus::Done, ['ok' => true, 'folders' => [['id' => 'a', 'label' => 'A', 'state' => 'x']]], 'satellite_bad_result'],
    'not a result' => [JobStatus::Done, ['hello' => 'world'], 'satellite_bad_result'],
    'its own failure class' => [JobStatus::Done, ['ok' => false, 'error_class' => 'unauthorized'], 'unauthorized'],
]);

it('runs the job on the satellite with its own key against its own Syncthing only', function () {
    syncthingFake();
    $runner = new JobRunner(LocalRoots::of([]), '0.1.0', syncthingKey: 'satellite-marker', syncthingUrl: FOLDERS_URL);

    $outcome = $runner->run('syncthing_folders', ['base_url' => FOLDERS_URL]);

    expect($outcome->status)->toBe('done')->and($outcome->result['ok'])->toBeTrue()->and($outcome->result['folders'])->toHaveCount(3)
        ->and(json_encode($outcome->result))->not->toContain('satellite-marker');
    Http::assertSent(fn (Request $r) => $r->hasHeader('X-API-Key', 'satellite-marker'));

    Http::fake();
    expect($runner->run('syncthing_folders', ['base_url' => 'http://elsewhere.example.invalid:8384'])->result)->toBe(['error' => 'address_not_allowed'])
        ->and($runner->run('syncthing_folders', [])->result)->toBe(['error' => 'invalid_payload']);
    Http::assertNothingSent();
});

it('asks nothing without a key', function () {
    Http::fake();
    $this->connection->forceFill(['api_key' => null])->save();

    expect($this->actingAs($this->operator)->getJson('/api/v1/app/connections/st/folders')->json())->toBe(['ok' => false, 'error_class' => 'no_key']);
    Http::assertNothingSent();
});
