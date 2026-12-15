<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Connections\ConnectionTester;
use App\Connections\ProbeResult;
use App\Connections\ProbeState;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteDispatcher;
use App\Satellites\SatelliteJobs;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| The probes of the five kinds (task 19): each reads the version from one
| endpoint of the service, sends the key in a header, and turns whatever comes
| back into a ProbeResult of four states and a fixed vocabulary of error
| classes. No text of the other side is passed on.
*/

const PROBED = [
    'sonarr' => [ConnectionKind::Sonarr, '/api/v3/system/status', 'X-Api-Key', '4.0.11.2680'],
    'radarr' => [ConnectionKind::Radarr, '/api/v3/system/status', 'X-Api-Key', '5.14.0.9383'],
    'prowlarr' => [ConnectionKind::Prowlarr, '/api/v1/system/status', 'X-Api-Key', '1.30.2.4939'],
    'syncthing' => [ConnectionKind::Syncthing, '/rest/system/version', 'X-API-Key', 'v2.1.7'],
    'plex' => [ConnectionKind::Plex, '/', 'X-Plex-Token', '1.41.2.9200-c6bbc1b53'],
];

function probed(Connection $c): ProbeResult
{
    return app(ConnectionTester::class)->test($c);
}

it('reads the version from the documented endpoint', function (ConnectionKind $kind, string $path, string $header, string $version) {
    Http::fake(['*' => Http::response(versionBody($kind, $version), 200)]);
    $c = connectionOf($kind, ['base_url' => 'http://svc.example.invalid:8989/base']);

    $result = probed($c);

    expect($result->state)->toBe(ProbeState::Ok)
        ->and($result->version)->toBe($version)
        ->and($result->errorClass)->toBeNull()
        ->and($result->latencyMs)->toBeInt();
    Http::assertSent(fn (Request $request) => $request->url() === 'http://svc.example.invalid:8989/base'.($path === '/' ? '/' : $path)
        && $request->hasHeader($header, CONNECTION_KEY_MARKER)
        && $request->method() === 'GET');
})->with(PROBED);

it('sends the key in a header and never in the address', function (ConnectionKind $kind) {
    Http::fake(['*' => Http::response(versionBody($kind, '1.2.3'), 200)]);

    probed(connectionOf($kind));

    Http::assertSent(fn (Request $request) => ! str_contains($request->url(), CONNECTION_KEY_MARKER) && $request->body() === '');
})->with(array_map(fn (array $row) => $row[0], PROBED));

it('maps 401 to unauthorized', function (ConnectionKind $kind) {
    Http::fake(['*' => Http::response(['message' => 'Unauthorized'], 401)]);

    $result = probed(connectionOf($kind));

    expect($result->state)->toBe(ProbeState::Unauthorized)->and($result->version)->toBeNull();
})->with(array_map(fn (array $row) => $row[0], PROBED));

it('maps the 403 of a syncthing that does not know the key to unauthorized', function () {
    Http::fake(['*' => Http::response('CSRF Error', 403)]);

    expect(probed(connectionOf(ConnectionKind::Syncthing))->state)->toBe(ProbeState::Unauthorized);
});

it('marks a plex connection reauth_required on 401', function () {
    Http::fake(['*' => Http::sequence()->push('', 401)->push(versionBody(ConnectionKind::Plex, '1.41.2'), 200)]);
    $plex = connectionOf(ConnectionKind::Plex);

    $result = probed($plex);

    expect($result->state)->toBe(ProbeState::Unauthorized)
        ->and($result->errorClass)->toBe('reauth_required')
        ->and($plex->fresh()->last_status['reauth_required'])->toBeTrue()
        ->and($plex->fresh()->reauthRequired())->toBeTrue();

    // No quiet carrying on: the next good answer, and only that, clears it.
    probed($plex);
    expect($plex->fresh()->reauthRequired())->toBeFalse();
});

it('does not call another kind reauth_required', function () {
    Http::fake(['*' => Http::response('', 401)]);
    $sonarr = connectionOf(ConnectionKind::Sonarr);

    probed($sonarr);

    expect($sonarr->fresh()->last_status['reauth_required'])->toBeFalse()->and($sonarr->fresh()->reauthRequired())->toBeFalse();
});

it('reports unreachable after the timeout', function () {
    // A server that takes the connection and never answers: only the total timeout ends the request.
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    $c = connectionOf(ConnectionKind::Sonarr, ['base_url' => "http://127.0.0.1:{$port}"]);

    $started = microtime(true);
    $result = probed($c);
    $took = microtime(true) - $started;
    fclose($server);

    expect($result->state)->toBe(ProbeState::Unreachable)
        ->and($result->errorClass)->toBe('timeout')
        ->and($result->latencyMs)->toBeNull()
        ->and($took)->toBeLessThan(11.0)
        ->and($took)->toBeGreaterThan(9.0);
});

it('reports unreachable when nobody listens', function () {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $result = probed(connectionOf(ConnectionKind::Radarr, ['base_url' => "http://127.0.0.1:{$port}"]));

    expect($result->state)->toBe(ProbeState::Unreachable)->and($result->errorClass)->toBe('connect_failed');
});

it('maps a transport exception to unreachable without its message', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host: secret-host.example.invalid with key '.CONNECTION_KEY_MARKER));
    $c = connectionOf(ConnectionKind::Prowlarr);

    $result = probed($c);

    expect($result->state)->toBe(ProbeState::Unreachable)
        ->and($result->errorClass)->toBe('dns_failed')
        ->and(json_encode($c->fresh()->last_status))->not->toContain('secret-host')->not->toContain(CONNECTION_KEY_MARKER);
});

it('never echoes the upstream error body', function (int $status, string $body) {
    Http::fake(['*' => Http::response($body, $status)]);
    $c = connectionOf(ConnectionKind::Sonarr);

    $result = probed($c);

    $seen = json_encode([$result->toArray(), $c->fresh()->last_status]);
    expect($seen)->not->toContain('UPSTREAM-MARKER')
        ->and($result->state)->toBe(ProbeState::Unexpected);
})->with([
    'server error' => [500, '{"error":"UPSTREAM-MARKER stack trace /var/lib/secret"}'],
    'not found' => [404, '<html>UPSTREAM-MARKER</html>'],
    'an ok without json' => [200, 'UPSTREAM-MARKER'],
    'json without a version' => [200, '{"detail":"UPSTREAM-MARKER"}'],
    'a version that is not a version' => [200, '{"version":"<script>UPSTREAM-MARKER</script>"}'],
    'a version of the wrong type' => [200, '{"version":{"x":"UPSTREAM-MARKER"}}'],
]);

it('names the unexpected answers by class', function (int $status, string $class) {
    Http::fake(['*' => Http::response('{}', $status)]);

    expect(probed(connectionOf(ConnectionKind::Radarr))->errorClass)->toBe($class);
})->with([[200, 'bad_response'], [404, 'not_found'], [403, 'forbidden'], [500, 'bad_status'], [502, 'bad_gateway'], [503, 'bad_gateway'], [504, 'bad_gateway'], [302, 'redirected'], [401, 'unauthorized']]);

// "Not reachable" is a real failure of the connection and says which one: a name that does not resolve, a port
// nobody listens on, a network that cannot be reached, a refused certificate, a cut connection, no answer in time.
// Only the number of the cURL error is read; the message (with the address and headers in it) is never passed on.
it('names a transport failure by its class and never quotes it', function (string $message, string $class) {
    Http::fake(fn () => throw new ConnectionException($message.' https://secret-host.example.invalid/api key '.CONNECTION_KEY_MARKER));
    $c = connectionOf(ConnectionKind::Prowlarr);

    $result = probed($c);

    expect($result->state)->toBe(ProbeState::Unreachable)
        ->and($result->errorClass)->toBe($class)
        ->and(json_encode($c->fresh()->last_status))->not->toContain('secret-host')->not->toContain(CONNECTION_KEY_MARKER);
})->with([
    'timeout' => ['cURL error 28: Operation timed out', 'timeout'],
    'dns' => ['cURL error 6: Could not resolve host', 'dns_failed'],
    'refused' => ['cURL error 7: Failed to connect: Connection refused', 'refused'],
    'no route' => ['cURL error 7: Failed to connect: Network is unreachable', 'network_unreachable'],
    'other connect error' => ['cURL error 7: Failed to connect', 'connect_failed'],
    'certificate' => ['cURL error 60: SSL certificate problem', 'tls_failed'],
    'handshake' => ['cURL error 35: SSL connect error', 'tls_failed'],
    'empty reply' => ['cURL error 52: Empty reply from server', 'connection_reset'],
    'reset' => ['cURL error 56: Recv failure: Connection reset by peer', 'connection_reset'],
    'no number at all' => ['something broke', 'connect_failed'],
]);

it('says a 401 is a 401 and an answer from the wrong place is not a key problem', function (int $status, ProbeState $state, string $class) {
    Http::fake(['*' => Http::response('', $status)]);

    $result = probed(connectionOf(ConnectionKind::Prowlarr));

    expect($result->state)->toBe($state)->and($result->errorClass)->toBe($class);
})->with([
    '401 key' => [401, ProbeState::Unauthorized, 'unauthorized'],
    '403 blocked' => [403, ProbeState::Unexpected, 'forbidden'],
    '404 not this service' => [404, ProbeState::Unexpected, 'not_found'],
    '502 behind a proxy' => [502, ProbeState::Unexpected, 'bad_gateway'],
]);

it('does not follow a redirect to another host, with the key or without', function () {
    $stub = startProbeStub();
    // The probe adds its endpoint to the address; /redirect/... answers 302 to the same server under another name.
    $result = probed(connectionOf(ConnectionKind::Sonarr, ['base_url' => $stub['url'].'/redirect']));

    $seen = probeStubRequests($stub['log']);
    expect($result->state)->toBe(ProbeState::Unexpected)
        ->and($result->errorClass)->toBe('redirected')
        ->and($seen)->toHaveCount(1)
        ->and($seen[0]['key'])->toBeTrue()
        ->and($seen[0]['host'])->toStartWith('127.0.0.1');
});

it('tests a syncthing connection through its satellite', function () {
    Http::fake();
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['probe', 'syncthing_check'], 'last_seen_at' => now()]);
    $c = connectionOf(ConnectionKind::Syncthing, ['via_satellite_id' => $satellite->id, 'api_key' => null, 'base_url' => 'http://127.0.0.1:8384']);

    $jobs = app(SatelliteJobs::class);
    // The satellite answers while the central waits.
    $answer = function (int $milliseconds) use ($jobs, $satellite): void {
        $job = $jobs->claim($satellite);
        if ($job !== null) {
            $jobs->finish($satellite, $job->id, JobStatus::Done, ['state' => 'ok', 'version' => 'v2.1.7', 'latency_ms' => 12, 'error_class' => null]);
        }
    };
    app()->instance(SatelliteDispatcher::class, new SatelliteDispatcher($jobs, $answer));

    $result = probed($c);

    $job = $satellite->jobs()->sole();
    expect($result->state)->toBe(ProbeState::Ok)
        ->and($result->version)->toBe('v2.1.7')
        ->and($job->type)->toBe(JobType::SyncthingCheck)
        // The key stays with the satellite: the job names the address and nothing else.
        ->and($job->payload)->toBe(['base_url' => 'http://127.0.0.1:8384'])
        ->and($c->fresh()->last_status['state'])->toBe('ok');
    Http::assertNothingSent();
});

it('maps what a satellite cannot do to unreachable and never passes its text on', function (JobStatus $status, ?array $result, string $class) {
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['syncthing_check'], 'last_seen_at' => now()]);
    $c = connectionOf(ConnectionKind::Syncthing, ['via_satellite_id' => $satellite->id, 'api_key' => null]);
    $jobs = app(SatelliteJobs::class);
    app()->instance(SatelliteDispatcher::class, new SatelliteDispatcher($jobs, function () use ($jobs, $satellite, $status, $result): void {
        $job = $jobs->claim($satellite);
        if ($job !== null && $status !== JobStatus::Expired) {
            $jobs->finish($satellite, $job->id, $status, $result);
        }
    }));

    $probe = $status === JobStatus::Expired ? app(ConnectionTester::class)->test($c, satelliteWaitSeconds: 0) : probed($c);

    expect($probe->state)->toBe($class === 'satellite_bad_result' ? ProbeState::Unexpected : ProbeState::Unreachable)
        ->and($probe->errorClass)->toBe($class)
        ->and(json_encode($probe->toArray()))->not->toContain('SATELLITE-MARKER');
})->with([
    'the satellite failed' => [JobStatus::Failed, ['error' => 'SATELLITE-MARKER /srv/secret'], 'satellite_failed'],
    'nobody took the job' => [JobStatus::Expired, null, 'satellite_timeout'],
    'a state that does not exist' => [JobStatus::Done, ['state' => 'SATELLITE-MARKER', 'version' => '1.0'], 'satellite_bad_result'],
    'a version that is not one' => [JobStatus::Done, ['state' => 'ok', 'version' => '<b>SATELLITE-MARKER</b>'], 'satellite_bad_result'],
    'no result at all' => [JobStatus::Done, null, 'satellite_bad_result'],
]);

it('says the satellite is unavailable when it is revoked or does not know the job type', function () {
    $satellite = Satellite::query()->create(['name' => 'Old', 'capabilities' => ['probe'], 'last_seen_at' => now()]);
    $c = connectionOf(ConnectionKind::Syncthing, ['via_satellite_id' => $satellite->id, 'api_key' => null]);

    $result = probed($c);

    expect($result->state)->toBe(ProbeState::Unreachable)->and($result->errorClass)->toBe('satellite_failed');
});

it('refuses to test through a satellite for any kind but syncthing', function () {
    Http::fake();
    $satellite = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['syncthing_check']]);

    expect(fn () => connectionOf(ConnectionKind::Sonarr, ['via_satellite_id' => $satellite->id]))->toThrow(QueryException::class, 'connections_satellite_only_syncthing');
});

it('refuses an address that is not http or https before it sends anything', function (string $url) {
    Http::fake();
    $c = Connection::query()->forceCreate(['kind' => 'sonarr', 'slug' => 'raw', 'name' => 'Raw', 'base_url' => $url, 'api_key' => encrypt('x'), 'created_at' => now(), 'updated_at' => now()]);

    $result = probed($c->fresh());

    expect($result->state)->toBe(ProbeState::Unexpected)->and($result->errorClass)->toBe('invalid_address');
    Http::assertNothingSent();
})->with(['file' => 'file:///etc/passwd', 'ftp' => 'ftp://x.example.invalid', 'userinfo' => 'http://user:pw@x.example.invalid', 'no host' => 'http:///x', 'a query' => 'http://x.example.invalid/?k=v']);

it('reports unauthorized without a request when no key is stored', function () {
    Http::fake();
    $c = connectionOf(ConnectionKind::Plex, ['api_key' => null]);

    $result = probed($c);

    expect($result->state)->toBe(ProbeState::Unauthorized)->and($result->errorClass)->toBe('reauth_required');
    Http::assertNothingSent();
});

it('stores the result with the time of the check', function () {
    Http::fake(['*' => Http::response(versionBody(ConnectionKind::Sonarr, '4.0.11'), 200)]);
    $c = connectionOf();

    probed($c);

    expect($c->fresh()->last_status)->toMatchArray(['state' => 'ok', 'version' => '4.0.11', 'error_class' => null, 'reauth_required' => false])
        ->and($c->fresh()->last_checked_at)->not->toBeNull();
});

// A 401 asks for a new sign-in; only a good answer or a new sign-in takes the request back. An answer that
// says nothing about the token (a timeout, no connection, a server error) must not (review of task 19, I2).
it('keeps reauth_required through an inconclusive test until an ok one', function (callable $inconclusive) {
    $plex = connectionOf(ConnectionKind::Plex);
    $answers = Http::sequence()->push('', 401);
    $inconclusive($answers);
    $answers->push(versionBody(ConnectionKind::Plex, '1.41.2'), 200);
    Http::fake(['*' => $answers]);

    probed($plex);
    expect($plex->fresh()->reauthRequired())->toBeTrue();

    probed($plex->fresh());
    $after = $plex->fresh();
    expect($after->last_status['state'])->not->toBe('ok')->and($after->reauthRequired())->toBeTrue();

    probed($plex->fresh());
    expect($plex->fresh()->reauthRequired())->toBeFalse();
})->with([
    'a server error' => [fn ($answers) => $answers->push('', 503)],
    'a refused connection' => [fn ($answers) => $answers->pushFailedConnection('cURL error 7: connection refused')],
    'a timeout' => [fn ($answers) => $answers->pushFailedConnection('cURL error 28: timed out')],
]);

// A result belongs to the satellite that produced it: moving the connection to another satellite at the same
// address meanwhile must not leave it standing as the answer of the new one.
it('does not store a satellite result for a connection that moved to another satellite meanwhile', function () {
    Http::fake();
    $a = Satellite::query()->create(['name' => 'Cellar', 'capabilities' => ['probe', 'syncthing_check'], 'last_seen_at' => now()]);
    $b = Satellite::query()->create(['name' => 'Attic', 'capabilities' => ['probe', 'syncthing_check'], 'last_seen_at' => now()]);
    $c = connectionOf(ConnectionKind::Syncthing, ['via_satellite_id' => $a->id, 'api_key' => null, 'base_url' => 'http://127.0.0.1:8384']);

    $jobs = app(SatelliteJobs::class);
    $answer = function (int $milliseconds) use ($jobs, $a, $c, $b): void {
        $job = $jobs->claim($a);
        if ($job !== null) {
            $c->newQuery()->whereKey($c->getKey())->update(['via_satellite_id' => $b->id]);
            $jobs->finish($a, $job->id, JobStatus::Done, ['state' => 'ok', 'version' => 'v2.1.7', 'latency_ms' => 12, 'error_class' => null]);
        }
    };
    app()->instance(SatelliteDispatcher::class, new SatelliteDispatcher($jobs, $answer));

    probed($c);

    expect($c->fresh()->last_status)->toBeNull()->and($c->fresh()->last_checked_at)->toBeNull();
});

it('keeps a Plex that asked for a new sign-in asking when a later test is only blocked with 403', function () {
    $plex = connectionOf(ConnectionKind::Plex);
    $status = 401;
    Http::fake(function () use (&$status) {
        return Http::response('', $status);
    });
    probed($plex);
    expect($plex->fresh()->reauthRequired())->toBeTrue();

    $status = 403;
    $result = probed($plex->fresh());

    expect($result->errorClass)->toBe('forbidden')->and($plex->fresh()->reauthRequired())->toBeTrue();
});
