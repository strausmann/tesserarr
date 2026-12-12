<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\Satellite;
use App\Satellites\SatelliteJobs;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\PersonalAccessToken;

/*
| tesserarr:satellite:register and tesserarr:satellite:revoke: the console
| registers a satellite (the first one included: no page is needed) and prints
| its token once; it revokes one by name. Both are logged from the console.
*/

it('registers a satellite, prints the token once on a line of its own and logs it', function () {
    $exit = Artisan::call('tesserarr:satellite:register', ['name' => 'Garage']);
    $output = Artisan::output();

    $satellite = Satellite::query()->sole();
    preg_match('~^(\d+\|tsr_[A-Za-z0-9]+)$~m', $output, $match);

    expect($exit)->toBe(0)
        ->and($match)->toHaveCount(2)
        ->and(substr_count($output, $match[1]))->toBe(1)
        ->and(PersonalAccessToken::findToken($match[1])->abilities)->toBe(['satellite.execute'])
        ->and($satellite->name)->toBe('Garage')
        ->and(AuditEntry::query()->where('action', AuditAction::SatelliteRegistered->value)->sole()->actor_type)->toBe('cli');
});

it('refuses a name that is taken or not a name, and says why without a token', function (string $name, string $says) {
    Artisan::call('tesserarr:satellite:register', ['name' => 'Garage']);

    $exit = Artisan::call('tesserarr:satellite:register', ['name' => $name]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain($says)->not->toContain('tsr_')
        ->and(Satellite::query()->count())->toBe(1);
})->with([
    'taken' => ['garage', 'exists already'],
    'empty' => ['  ', '1 to 80 characters'],
]);

it('revokes a satellite by name: the token ends, open jobs are given up', function () {
    Artisan::call('tesserarr:satellite:register', ['name' => 'Garage']);
    $satellite = Satellite::query()->sole();
    $satellite->forceFill(['capabilities' => ['probe']])->save();
    $job = app(SatelliteJobs::class)->enqueue($satellite, JobType::Probe, []);

    $exit = Artisan::call('tesserarr:satellite:revoke', ['name' => 'Garage']);

    expect($exit)->toBe(0)
        ->and($satellite->fresh()->revoked_at)->not->toBeNull()
        ->and($satellite->tokens()->count())->toBe(0)
        ->and($job->fresh()->status)->toBe(JobStatus::Expired)
        ->and(AuditEntry::query()->where('action', AuditAction::SatelliteRevoked->value)->count())->toBe(1);
});

it('says so when no satellite has that name', function () {
    $exit = Artisan::call('tesserarr:satellite:revoke', ['name' => 'Nowhere']);

    expect($exit)->toBe(1)->and(Artisan::output())->toContain('No satellite');
});
