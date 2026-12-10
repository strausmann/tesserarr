<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Authorization\Permission;
use App\Authorization\Roles;
use App\MediaShares\MediaShare;
use App\Mfa\SecurityAction;
use App\Models\User;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\PersonalAccessToken;

/*
| The satellites page (task 18, Satellites.dc.html): `satellites.manage`; a new
| satellite's token comes back once, behind a fresh second factor, never in a
| page prop, the audit log or a cache; probe and revoke are logged.
*/

beforeEach(function () {
    $this->operator = User::factory()->operator()->create();
});

/** The session API as the interface calls it, with a fresh second factor. */
function satelliteApp(User $user, bool $confirmed = true)
{
    $request = test()->actingAs($user, 'web')->withHeader('X-Requested-With', 'tesserarr');

    return $confirmed ? $request->withSession(confirmedFor($user, ...SecurityAction::cases())) : $request;
}

it('lists the satellites with state, last job and shares, and never a token', function () {
    $seen = Satellite::query()->create(['name' => 'Keller', 'version' => '0.1.0', 'protocol' => 1, 'capabilities' => ['probe'], 'roots' => ['tv'], 'last_seen_at' => now()]);
    $seen->createToken('satellite', ['satellite.execute']);
    Satellite::query()->create(['name' => 'Garage']);
    Satellite::query()->forceCreate(['name' => 'Alt', 'revoked_at' => now()]);
    MediaShare::query()->create(['name' => 'Filme', 'site_type' => 'satellite', 'satellite_id' => $seen->id, 'root_name' => 'tv']);
    app(SatelliteJobs::class)->enqueue($seen, JobType::Probe, []);   // an older job: the page shows the newest
    $job = app(SatelliteJobs::class)->enqueue($seen, JobType::Probe, []);

    $this->actingAs($this->operator)->get('/satellites')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/Satellites')
        // Active first (by name), revoked last.
        ->where('satellites.0.name', 'Garage')
        ->where('satellites.0.state', 'waiting')
        ->where('satellites.1.name', 'Keller')
        ->where('satellites.1.state', 'online')
        ->where('satellites.1.shares', ['Filme'])
        ->where('satellites.1.last_job.id', $job->id)
        ->where('satellites.1.last_job.status', 'queued')
        ->where('satellites.1.token_last_used_at', null)
        ->where('satellites.2.state', 'revoked')
        ->where('protocols', [1])
        ->missing('satellites.0.token')
        ->missing('satellites.1.tokens'));
});

it('needs satellites.manage', function () {
    $friend = User::factory()->withRole(Roles::USER)->create();
    $viewer = accountWithCustomRole(Permission::AuditView);

    $this->actingAs($friend)->get('/satellites')->assertForbidden();
    $this->actingAs($viewer)->get('/satellites')->assertForbidden();
    satelliteApp($friend)->postJson('/api/v1/app/satellites', ['name' => 'Garage'])->assertForbidden();
    satelliteApp($viewer)->postJson('/api/v1/app/satellites', ['name' => 'Garage'])->assertForbidden();

    expect(Satellite::query()->count())->toBe(0);
});

it('registers a satellite and answers with the token once, not cached, not logged', function () {
    $response = satelliteApp($this->operator)->postJson('/api/v1/app/satellites', ['name' => ' Garage ']);

    $response->assertCreated()->assertJsonPath('satellite.name', 'Garage')->assertJsonPath('satellite.state', 'waiting');
    $plain = $response->json('plain_text');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($plain)->toContain('|tsr_')
        ->and(PersonalAccessToken::findToken($plain)->abilities)->toBe(['satellite.execute'])
        ->and(json_encode(AuditEntry::query()->get()->toArray()))->not->toContain($plain)
        ->and(json_encode($response->json('satellite')))->not->toContain('tsr_');

    // The next page load does not carry it.
    $this->actingAs($this->operator)->get('/satellites')->assertInertia(fn (Assert $page) => $page->has('satellites', 1));
    expect($this->actingAs($this->operator)->get('/satellites')->getContent())->not->toContain(explode('|', $plain)[1]);
});

it('asks for a fresh second factor before it registers one', function () {
    satelliteApp($this->operator, confirmed: false)->postJson('/api/v1/app/satellites', ['name' => 'Garage'])
        ->assertForbidden()->assertJson(['error' => 'confirmation_required', 'action' => 'issue_token']);

    expect(Satellite::query()->count())->toBe(0);
});

it('refuses a name that is taken or not a name', function (mixed $name) {
    Satellite::query()->create(['name' => 'Garage']);

    satelliteApp($this->operator)->postJson('/api/v1/app/satellites', ['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');

    expect(Satellite::query()->count())->toBe(1);
})->with(['taken' => 'garage', 'empty' => '', 'missing' => null, 'too long' => str_repeat('n', 81), 'a list' => [['x']]]);

it('sends a probe job and logs it', function () {
    $satellite = Satellite::query()->create(['name' => 'Keller', 'capabilities' => ['probe'], 'last_seen_at' => now()]);

    $response = satelliteApp($this->operator)->postJson("/api/v1/app/satellites/{$satellite->id}/probe")->assertStatus(202);

    $job = $satellite->jobs()->sole();
    expect($response->json('job'))->toBe(['id' => $job->id, 'status' => 'queued'])
        ->and($job->type)->toBe(JobType::Probe)
        ->and(AuditEntry::query()->where('action', AuditAction::SatelliteProbeSent->value)->sole()->subject_id)->toBe($satellite->id);
});

it('ends a probe at once for a satellite that has not named the capability yet', function () {
    $satellite = Satellite::query()->create(['name' => 'Garage']);

    satelliteApp($this->operator)->postJson("/api/v1/app/satellites/{$satellite->id}/probe")->assertStatus(202)->assertJsonPath('job.status', JobStatus::Failed->value);

    expect($satellite->jobs()->sole()->result)->toBe(['error' => 'unsupported']);
});

it('refuses a probe for a revoked satellite', function () {
    $satellite = Satellite::query()->forceCreate(['name' => 'Alt', 'revoked_at' => now()]);

    satelliteApp($this->operator)->postJson("/api/v1/app/satellites/{$satellite->id}/probe")->assertStatus(409)->assertJson(['message' => 'satellite_revoked']);

    expect($satellite->jobs()->count())->toBe(0);
});

it('revokes a satellite: token gone, jobs given up, shares stay, logged', function () {
    $satellite = Satellite::query()->create(['name' => 'Keller', 'capabilities' => ['probe']]);
    $satellite->createToken('satellite', ['satellite.execute']);
    $share = MediaShare::query()->create(['name' => 'Filme', 'site_type' => 'satellite', 'satellite_id' => $satellite->id, 'root_name' => 'tv']);
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);

    satelliteApp($this->operator)->deleteJson("/api/v1/app/satellites/{$satellite->id}")->assertNoContent();
    // Again: nothing more happens, and no second entry.
    satelliteApp($this->operator)->deleteJson("/api/v1/app/satellites/{$satellite->id}")->assertNoContent();

    expect($satellite->fresh()->revoked_at)->not->toBeNull()
        ->and($satellite->tokens()->count())->toBe(0)
        ->and($job->fresh()->status)->toBe(JobStatus::Expired)
        ->and($share->fresh())->not->toBeNull()
        ->and(AuditEntry::query()->where('action', AuditAction::SatelliteRevoked->value)->count())->toBe(1);
});

it('answers 404 for a satellite that does not exist', function () {
    satelliteApp($this->operator)->postJson('/api/v1/app/satellites/9999/probe')->assertNotFound();
    satelliteApp($this->operator)->deleteJson('/api/v1/app/satellites/9999')->assertNotFound();
});
