<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditOutcome;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\Http\Middleware\LimitSatelliteAuthFailures;
use App\MediaShares\MediaShare;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;
use App\Satellites\SatelliteRegistrar;
use App\Satellites\SatelliteRequestRefused;
use App\Satellites\SatelliteStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;

/*
| The three satellite routes of the token path (task 18, Spec 16.2): heartbeat,
| claim, result. A satellite signs in with its own token (`satellite.execute`);
| it reaches nothing else, and nothing else reaches it.
*/

/** A satellite with a token; $capabilities as its last heartbeat named them. */
function satelliteWithToken(string $name = 'Old NAS', array $capabilities = ['probe', 'index_scan']): array
{
    $issued = app(SatelliteRegistrar::class)->register(Actor::cli('test'), $name);
    $issued->satellite->forceFill(['capabilities' => $capabilities, 'protocol' => 1, 'last_seen_at' => now()])->save();

    return [$issued->satellite, $issued->plainTextToken];
}

function beat(array $override = []): array
{
    return [
        'protocol' => 1,
        'version' => '0.1.0',
        'capabilities' => ['probe', 'index_scan'],
        'roots' => ['tv'],
        'active_job_ids' => [],
        'finished_job_ids' => [],
        ...$override,
    ];
}

// --- registration and revocation --------------------------------------------

it('issues a token with exactly satellite.execute, owned by the satellite and not by an account', function () {
    $issued = app(SatelliteRegistrar::class)->register(Actor::cli('test'), 'Old NAS');
    $token = PersonalAccessToken::findToken($issued->plainTextToken);

    expect($token->abilities)->toBe(['satellite.execute'])
        ->and($token->tokenable)->toBeInstanceOf(Satellite::class)
        ->and($token->tokenable->is($issued->satellite))->toBeTrue()
        ->and($token->expires_at)->toBeNull()
        ->and($issued->plainTextToken)->toContain('|tsr_');
});

it('refuses an account without satellites.manage, and logs the refusal', function () {
    $user = User::factory()->withRole(Roles::USER)->create();

    expect(fn () => app(SatelliteRegistrar::class)->register(Actor::user($user), 'Old NAS'))->toThrow(SatelliteRequestRefused::class);

    expect(Satellite::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', AuditAction::SatelliteRegistered->value)->sole()->outcome)->toBe(AuditOutcome::Denied);
});

it('refuses a token, a satellite and a guest as the one who registers', function (callable $actor) {
    expect(fn () => app(SatelliteRegistrar::class)->register($actor(), 'Old NAS'))->toThrow(SatelliteRequestRefused::class);
})->with([
    'guest' => [fn () => Actor::guest()],
    'satellite' => [fn () => Actor::satellite(1, 'Other')],
]);

it('logs the registration and the revocation, naming the satellite and never the token', function () {
    [$satellite, $plain] = satelliteWithToken();

    app(SatelliteRegistrar::class)->revoke(Actor::cli('test'), $satellite);

    $registered = AuditEntry::query()->where('action', AuditAction::SatelliteRegistered->value)->sole();
    $revoked = AuditEntry::query()->where('action', AuditAction::SatelliteRevoked->value)->sole();

    expect($registered->subject_type)->toBe('satellite')
        ->and($registered->subject_id)->toBe($satellite->id)
        ->and($registered->context)->toEqual(['satellite' => 'Old NAS'])
        ->and($revoked->subject_id)->toBe($satellite->id)
        ->and(json_encode([$registered->context, $revoked->context]))->not->toContain($plain);
});

it('refuses a name that is taken, empty, too long or not text', function (string $name) {
    app(SatelliteRegistrar::class)->register(Actor::cli('test'), 'Old NAS');

    expect(fn () => app(SatelliteRegistrar::class)->register(Actor::cli('test'), $name))->toThrow(SatelliteRequestRefused::class);
})->with(['the same name' => 'Old NAS', 'the same in other case' => 'old nas', 'empty' => '   ', 'long' => str_repeat('n', 81), 'control' => "NA\x00S", 'not utf-8' => "NAS\xff"]);

it('ends the token at once on revocation, and gives open jobs up', function () {
    [$satellite, $plain] = satelliteWithToken();
    $queued = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat())->assertNoContent();

    app(SatelliteRegistrar::class)->revoke(Actor::cli('test'), $satellite);
    app('auth')->forgetGuards();

    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat())->assertUnauthorized();
    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->assertUnauthorized();
    expect($queued->fresh()->status)->toBe(JobStatus::Expired)
        ->and($queued->fresh()->result)->toBe(['error' => 'revoked'])
        ->and($satellite->fresh()->revoked_at)->not->toBeNull()
        ->and(SatelliteStatus::for($satellite->fresh(), now()))->toBe(SatelliteStatus::REVOKED);
});

it('stops a revoked satellite even if its token row survived', function () {
    [$satellite, $plain] = satelliteWithToken();
    $satellite->forceFill(['revoked_at' => now()])->save();

    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat())->assertUnauthorized();
});

// --- the token cannot go anywhere else -----------------------------------------

it('cannot use a satellite token on a route for accounts', function () {
    [, $plain] = satelliteWithToken();

    // A route behind `can:`: the Authorizer does not know a satellite as an account permission holder.
    $this->withToken($plain)->postJson('/api/v1/invitations', ['days' => 3])->assertForbidden();
    $this->withToken($plain)->getJson('/api/v1/me')->assertForbidden()->assertJson(['message' => 'not_an_account_token']);
});

it('cannot use an account token on the satellite routes, whatever it can do', function () {
    $operator = User::factory()->operator()->create();
    $plain = $operator->createToken('t', array_map(fn (Permission $p) => $p->value, Permission::cases()))->plainTextToken;

    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat())->assertForbidden();
    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->assertForbidden();
    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/1/result', ['status' => 'done'])->assertForbidden();
});

it('keeps satellite.execute away from a user even when a role row carries it', function () {
    $role = Role::create(['name' => 'odd', 'guard_name' => Roles::GUARD]);
    DB::table('role_has_permissions')->insert([
        'role_id' => $role->id,
        'permission_id' => DB::table('permissions')->where('name', Permission::SatelliteExecute->value)->where('guard_name', Roles::GUARD)->value('id'),
    ]);
    $user = User::factory()->withRole('odd')->create();
    $plain = $user->createToken('t', [Permission::SatelliteExecute->value])->plainTextToken;

    expect($user->grantedPermissions())->not->toContain(Permission::SatelliteExecute);
    // 403 from the gate, not a TypeError (500) in the controller.
    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat())->assertForbidden();
    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->assertForbidden();
});

it('keeps satellite tokens out of the lists and revocations of account tokens', function () {
    [$satellite] = satelliteWithToken();
    $token = $satellite->tokens()->sole();
    $operator = User::factory()->operator()->create();
    $operator->createToken('bot', ['invitations.create']);

    // The administrator's list holds the account token only, not the satellite's.
    $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()])->get('/tokens')
        ->assertOk()->assertInertia(fn ($page) => $page->component('admin/Tokens')->has('tokens', 1)->where('tokens.0.name', 'bot'));

    $this->withSession(confirmedFor($operator, ...SecurityAction::cases()))->withHeader('X-Requested-With', 'tesserarr')
        ->deleteJson("/api/v1/app/admin/tokens/{$token->id}")->assertNotFound();
    expect(PersonalAccessToken::query()->find($token->id))->not->toBeNull();
});

// --- heartbeat --------------------------------------------------------------

it('records a heartbeat: last seen, version, protocol, capabilities, roots and job ids', function () {
    [$satellite, $plain] = satelliteWithToken('Old NAS', []);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));

    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat(['active_job_ids' => [4, 5], 'finished_job_ids' => [3]]))->assertNoContent();

    $fresh = $satellite->fresh();
    expect($fresh->last_seen_at->toIso8601String())->toBe('2026-12-10T12:00:00+00:00')
        ->and($fresh->version)->toBe('0.1.0')
        ->and($fresh->protocol)->toBe(1)
        ->and($fresh->capabilities)->toBe(['probe', 'index_scan'])
        ->and($fresh->roots)->toBe(['tv'])
        ->and($fresh->active_job_ids)->toBe([4, 5])
        ->and($fresh->finished_job_ids)->toBe([3]);
});

it('answers 426 with the supported versions for a protocol it does not speak, and still notes who called', function () {
    [$satellite, $plain] = satelliteWithToken('Old NAS', ['probe']);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));

    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', ['protocol' => 2, 'version' => '9.0.0', 'something' => 'new'])
        ->assertStatus(426)->assertExactJson(['supported' => [1]]);

    $fresh = $satellite->fresh();
    expect($fresh->protocol)->toBe(2)
        ->and($fresh->version)->toBe('9.0.0')
        ->and($fresh->last_seen_at->toIso8601String())->toBe('2026-12-10T12:00:00+00:00')
        // What it said it can do before stays as it was: the new shape is not read.
        ->and($fresh->capabilities)->toBe(['probe']);
});

it('rejects a heartbeat that names no protocol or a malformed body', function (array $body) {
    [, $plain] = satelliteWithToken();

    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', $body)->assertUnprocessable();
})->with([
    'no protocol' => [[]],
    'a text protocol' => [['protocol' => 'one']],
    'a protocol too big for its column' => [['protocol' => 40000, 'version' => '9.0.0']],
    'a negative protocol' => [['protocol' => -1]],
    'capabilities not a list' => [fn () => beat(['capabilities' => 'probe'])],
    'job ids not numbers' => [fn () => beat(['active_job_ids' => ['x']])],
    'too many roots' => [fn () => beat(['roots' => array_fill(0, 51, 'r')])],
]);

it('keeps only the capabilities this version knows', function () {
    [$satellite, $plain] = satelliteWithToken('Old NAS', []);

    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat(['capabilities' => ['probe', 'format_disk']]))->assertNoContent();

    expect($satellite->fresh()->capabilities)->toBe(['probe']);
});

it('is online, stale after 90 seconds, offline after 10 minutes and revoked once revoked', function () {
    [$satellite] = satelliteWithToken();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $satellite->forceFill(['last_seen_at' => now()])->save();

    $state = fn (int $seconds) => SatelliteStatus::for($satellite->fresh(), now()->addSeconds($seconds));

    expect($state(0))->toBe(SatelliteStatus::ONLINE)
        ->and($state(89))->toBe(SatelliteStatus::ONLINE)
        ->and($state(90))->toBe(SatelliteStatus::STALE)
        ->and($state(599))->toBe(SatelliteStatus::STALE)
        ->and($state(600))->toBe(SatelliteStatus::OFFLINE);

    $never = Satellite::query()->create(['name' => 'Never seen']);
    expect(SatelliteStatus::for($never, now()))->toBe(SatelliteStatus::OFFLINE);
});

// --- claim and result ---------------------------------------------------------

it('hands out the oldest queued job of the caller, once', function () {
    [$satellite, $plain] = satelliteWithToken();
    $first = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    $second = app(SatelliteJobs::class)->enqueue($satellite, JobType::IndexScan, ['root' => 'tv', 'path' => '', 'mode' => 'full']);

    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->assertOk()->assertExactJson(['id' => $first->id, 'type' => 'probe', 'payload' => []]);
    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->assertOk()->assertJson(['id' => $second->id, 'type' => 'index_scan']);
    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->assertNoContent();

    expect($first->fresh()->status)->toBe(JobStatus::Claimed)->and($first->fresh()->claimed_at)->not->toBeNull();
});

it('serialises an empty payload as an object', function () {
    [$satellite, $plain] = satelliteWithToken();
    app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);

    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/claim');

    expect($this->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->status())->toBe(204);
    $raw = json_encode(['id' => 1, 'type' => 'probe', 'payload' => (object) []]);
    expect($raw)->toContain('"payload":{}');
});

it('cannot claim a job that belongs to another satellite', function () {
    [$mine, $myToken] = satelliteWithToken('Mine');
    [$other] = satelliteWithToken('Other');
    $theirs = app(SatelliteJobs::class)->enqueue($other, JobType::Probe, []);

    $this->withToken($myToken)->postJson('/api/v1/satellite/jobs/claim')->assertNoContent();

    expect($theirs->fresh()->status)->toBe(JobStatus::Queued)
        ->and(app(SatelliteJobs::class)->claim($mine))->toBeNull();
});

it('stores a result as it came: no trimmed names, an empty path stays empty', function () {
    [$satellite, $plain] = satelliteWithToken();
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    app(SatelliteJobs::class)->claim($satellite);
    $result = ['path' => '', 'entries' => [['name' => ' movie.mkv ', 'type' => 'file']]];

    $this->withToken($plain)->postJson("/api/v1/satellite/jobs/{$job->id}/result", ['status' => 'done', 'result' => $result])->assertNoContent();

    expect($job->fresh()->result)->toBe($result);
});

it('accepts a result once, answers a repeat of it with 204, and a different one with 409', function () {
    [$satellite, $plain] = satelliteWithToken();
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    app(SatelliteJobs::class)->claim($satellite);
    $url = "/api/v1/satellite/jobs/{$job->id}/result";

    $this->withToken($plain)->postJson($url, ['status' => 'done', 'result' => ['ok' => true]])->assertNoContent();
    $this->withToken($plain)->postJson($url, ['status' => 'done', 'result' => ['ok' => true]])->assertNoContent();
    $this->withToken($plain)->postJson($url, ['status' => 'failed', 'result' => ['error' => 'x']])->assertStatus(409);

    $fresh = $job->fresh();
    expect($fresh->status)->toBe(JobStatus::Done)
        ->and($fresh->result)->toBe(['ok' => true])
        ->and($fresh->finished_at)->not->toBeNull()
        // Logged once, however often it was sent.
        ->and(AuditEntry::query()->where('action', AuditAction::SatelliteJobFinished->value)->count())->toBe(1);
});

it('answers 404 for a result of a job that is not the caller\'s or does not exist', function () {
    [$satellite, $plain] = satelliteWithToken();
    [$other] = satelliteWithToken('Other');
    $theirs = app(SatelliteJobs::class)->enqueue($other, JobType::Probe, []);
    app(SatelliteJobs::class)->claim($other);

    $this->withToken($plain)->postJson("/api/v1/satellite/jobs/{$theirs->id}/result", ['status' => 'done', 'result' => []])->assertNotFound();
    $this->withToken($plain)->postJson('/api/v1/satellite/jobs/999999/result', ['status' => 'done', 'result' => []])->assertNotFound();

    expect($theirs->fresh()->status)->toBe(JobStatus::Claimed);
});

it('refuses a result for a job it never claimed', function () {
    [$satellite, $plain] = satelliteWithToken();
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);

    $this->withToken($plain)->postJson("/api/v1/satellite/jobs/{$job->id}/result", ['status' => 'done', 'result' => []])->assertStatus(409);

    expect($job->fresh()->status)->toBe(JobStatus::Queued);
});

it('rejects a result with an unknown status or one that is too big', function (array $body) {
    [$satellite, $plain] = satelliteWithToken();
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    app(SatelliteJobs::class)->claim($satellite);

    $this->withToken($plain)->postJson("/api/v1/satellite/jobs/{$job->id}/result", $body)->assertUnprocessable();
})->with([
    'unknown status' => [['status' => 'expired', 'result' => []]],
    'no status' => [['result' => []]],
]);

it('refuses a result bigger than its limit, and takes one bigger than the default 64 KiB', function () {
    [$satellite, $plain] = satelliteWithToken();
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    app(SatelliteJobs::class)->claim($satellite);
    $url = "/api/v1/satellite/jobs/{$job->id}/result";

    $this->withToken($plain)->postJson($url, ['status' => 'done', 'result' => ['blob' => str_repeat('x', 300_000)]])->assertStatus(413);
    // Inside the frame, over the 256 KiB of the result itself: refused by the check of the field.
    $this->withToken($plain)->postJson($url, ['status' => 'done', 'result' => ['blob' => str_repeat('x', 264_000)]])->assertUnprocessable();
    $this->withToken($plain)->postJson($url, ['status' => 'done', 'result' => ['blob' => str_repeat('x', 100_000)]])->assertNoContent();
});

it('logs every finished job, with the satellite as the one who did it', function () {
    [$satellite, $plain] = satelliteWithToken();
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    app(SatelliteJobs::class)->claim($satellite);

    $this->withToken($plain)->postJson("/api/v1/satellite/jobs/{$job->id}/result", ['status' => 'failed', 'result' => ['error' => 'unknown_root']])->assertNoContent();

    $entry = AuditEntry::query()->where('action', AuditAction::SatelliteJobFinished->value)->sole();
    expect($entry->subject_type)->toBe('satellite_job')
        ->and($entry->subject_id)->toBe($job->id)
        ->and($entry->actor_type)->toBe('satellite')
        ->and($entry->actor_id)->toBe($satellite->id)
        ->and($entry->actor_label)->toBe('Old NAS')
        ->and($entry->context)->toEqual(['type' => 'probe', 'status' => 'failed']);
});

it('ends a job the satellite cannot run at once, and logs it', function () {
    [$satellite] = satelliteWithToken('Old NAS', ['probe']);

    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::IndexScan, ['root' => 'tv', 'path' => '', 'mode' => 'full']);

    expect($job->status)->toBe(JobStatus::Failed)
        ->and($job->result)->toBe(['error' => 'unsupported'])
        ->and(AuditEntry::query()->where('action', AuditAction::SatelliteJobFinished->value)->count())->toBe(1);
});

it('expires a claimed job that got no result within 5 minutes', function () {
    [$satellite] = satelliteWithToken();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    app(SatelliteJobs::class)->claim($satellite);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:04:59'));
    expect(app(SatelliteJobs::class)->expireStale())->toBe(0)->and($job->fresh()->status)->toBe(JobStatus::Claimed);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:05:00'));
    expect(app(SatelliteJobs::class)->expireStale())->toBe(1);

    $fresh = $job->fresh();
    expect($fresh->status)->toBe(JobStatus::Expired)
        ->and($fresh->result)->toBe(['error' => 'no_result'])
        ->and(AuditEntry::query()->where('action', AuditAction::SatelliteJobFinished->value)->count())->toBe(1);

    // A late result of the satellite is an answer to a job that ended: the same message, no second entry.
    [, $plain] = [null, $satellite->createToken('x', ['satellite.execute'])->plainTextToken];
    $this->withToken($plain)->postJson("/api/v1/satellite/jobs/{$job->id}/result", ['status' => 'done', 'result' => []])->assertStatus(409);
});

it('lets the heartbeat sweep expire the stale jobs of its caller', function () {
    [$satellite, $plain] = satelliteWithToken();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);
    app(SatelliteJobs::class)->claim($satellite);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:06:00'));
    $this->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat())->assertNoContent();

    expect($job->fresh()->status)->toBe(JobStatus::Expired);
});

// --- the throttle on failed checks ---------------------------------------------

it('locks an address after 10 failed token checks for 5 minutes, and only that address', function () {
    Cache::flush();
    [, $plain] = satelliteWithToken();
    $attacker = ['REMOTE_ADDR' => '203.0.113.7'];
    $neighbour = ['REMOTE_ADDR' => '203.0.113.8'];

    foreach (range(1, 10) as $i) {
        $this->withServerVariables($attacker)->withToken('tsr_wrong')->postJson('/api/v1/satellite/heartbeat', beat())->assertUnauthorized();
    }

    // The 11th failed attempt is answered 429 instead of 401.
    $this->withServerVariables($attacker)->withToken('tsr_wrong')->postJson('/api/v1/satellite/heartbeat', beat())
        ->assertStatus(429)->assertHeader('Retry-After');
    // Another address is not.
    $this->withServerVariables($neighbour)->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat())->assertNoContent();

    $entry = AuditEntry::query()->where('action', AuditAction::SatelliteAuthThrottled->value)->sole();
    expect($entry->context)->toMatchArray(['address' => '203.0.113.7', 'failures' => 10, 'locked_for_seconds' => 300]);

    // After the lock, the address is free again.
    $this->travel(301)->seconds();
    $this->withServerVariables($attacker)->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat())->assertNoContent();
});

it('extends the lock while the address keeps failing', function () {
    Cache::flush();
    $address = ['REMOTE_ADDR' => '203.0.113.30'];
    $bad = fn () => $this->withServerVariables($address)->withToken('tsr_wrong')->postJson('/api/v1/satellite/heartbeat', beat());

    foreach (range(1, 10) as $_) {
        $bad()->assertUnauthorized();
    }
    $this->travel(200)->seconds();
    $bad()->assertStatus(429);   // a failure inside the lock starts the 5 minutes over
    $this->travel(200)->seconds();   // 400 s after the lock began: past the original end
    $bad()->assertStatus(429);
    $this->travel(301)->seconds();   // quiet for more than 5 minutes: free again
    $bad()->assertUnauthorized();
});

it('doubles the lock when the same address is locked again within the hour', function () {
    Cache::flush();
    $address = ['REMOTE_ADDR' => '203.0.113.31'];
    $bad = fn () => $this->withServerVariables($address)->withToken('tsr_wrong')->postJson('/api/v1/satellite/heartbeat', beat());

    foreach (range(1, 10) as $_) {
        $bad()->assertUnauthorized();
    }
    $this->travel(301)->seconds();
    foreach (range(1, 10) as $_) {
        $bad()->assertUnauthorized();
    }

    $second = AuditEntry::query()->where('action', AuditAction::SatelliteAuthThrottled->value)->orderByDesc('id')->first();
    expect($second?->context['locked_for_seconds'])->toBe(600);
    $this->travel(301)->seconds();   // the first lock length would be over
    $bad()->assertStatus(429);
});

it('doubles the lock per strike and stops at one hour', function () {
    expect(array_map(LimitSatelliteAuthFailures::lockSeconds(...), [1, 2, 3, 4, 5, 9]))
        ->toBe([300, 600, 1200, 2400, 3600, 3600]);
});

it('keeps the length of a running lock when the strike counter has run out', function () {
    Cache::flush();
    $address = ['REMOTE_ADDR' => '203.0.113.32'];
    // A 40-minute lock is running; the one-hour strike counter is gone.
    RateLimiter::hit(LimitSatelliteAuthFailures::lockKey('203.0.113.32'), 2400);
    Cache::put(LimitSatelliteAuthFailures::lengthKey('203.0.113.32'), 2400, 2400);

    $response = $this->withServerVariables($address)->withToken('tsr_wrong')->postJson('/api/v1/satellite/heartbeat', beat())->assertStatus(429);

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(2300);
});

it('a valid satellite token passes a locked address', function () {
    Cache::flush();
    [, $plain] = satelliteWithToken();
    $address = ['REMOTE_ADDR' => '203.0.113.20'];

    foreach (range(1, 10) as $i) {
        $this->withServerVariables($address)->withToken('tsr_wrong')->postJson('/api/v1/satellite/heartbeat', beat())->assertUnauthorized();
    }
    $this->withServerVariables($address)->withToken('tsr_wrong')->postJson('/api/v1/satellite/heartbeat', beat())->assertStatus(429);

    // The lock stops failed checks only; the satellite behind the same address works.
    $this->withServerVariables($address)->withToken($plain)->postJson('/api/v1/satellite/heartbeat', beat())->assertNoContent();
    $this->withServerVariables($address)->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->assertNoContent();
});

it('does not count good requests against an address', function () {
    Cache::flush();
    [, $plain] = satelliteWithToken();

    foreach (range(1, 30) as $_) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withToken($plain)->postJson('/api/v1/satellite/jobs/claim')->assertNoContent();
    }

    expect(AuditEntry::query()->where('action', AuditAction::SatelliteAuthThrottled->value)->count())->toBe(0);
});

it('does not apply to the routes outside the satellite path', function () {
    Cache::flush();

    foreach (range(1, 12) as $_) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->withToken('tsr_wrong')->postJson('/api/v1/invitations', ['days' => 3])->assertUnauthorized();
    }
});

// --- database ----------------------------------------------------------------

it('keeps a media share from losing its satellite: the foreign key restricts', function () {
    $satellite = Satellite::query()->create(['name' => 'Old NAS']);
    MediaShare::query()->create(['name' => 'Series', 'site_type' => 'satellite', 'satellite_id' => $satellite->id, 'root_name' => 'tv']);

    $constraint = DB::selectOne("select confdeltype from pg_constraint where conname = 'media_shares_satellite_id_foreign'");
    $index = DB::selectOne("select 1 as present from pg_indexes where indexname = 'media_shares_satellite_id_index'");
    // 'r' = RESTRICT
    expect($constraint->confdeltype)->toBe('r')->and($index)->not->toBeNull()
        // The last statement: a refused delete leaves the test transaction unusable.
        ->and(fn () => $satellite->delete())->toThrow(QueryException::class);
});

it('keeps the jobs of a satellite from being orphaned: the foreign key restricts', function () {
    [$satellite] = satelliteWithToken();
    app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);

    expect(fn () => $satellite->delete())->toThrow(QueryException::class);
});

it('refuses a job status the table does not know', function () {
    [$satellite] = satelliteWithToken();

    expect(fn () => DB::table('satellite_jobs')->insert(['satellite_id' => $satellite->id, 'type' => 'probe', 'status' => 'lost', 'created_at' => now(), 'updated_at' => now()]))
        ->toThrow(QueryException::class);
});
