<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| Token API under /api/v1 (middleware group "token-api"), central role only.
| A bearer token and nothing else signs a request in (ADR-0007). Every route
| names its permission with `can:` (exported as the token ability) or is
| self-service; a route that changes something carries
| ->defaults('audited', true) (tests/Feature/Security/RouteInventoryTest.php).
*/

use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\Satellite\ClaimJobController;
use App\Http\Controllers\Api\Satellite\HeartbeatController;
use App\Http\Controllers\Api\Satellite\IndexBatchController;
use App\Http\Controllers\Api\Satellite\SubmitResultController;
use App\Http\Controllers\Api\ShareSummaryController;
use App\Http\Middleware\LimitRequestBody;
use App\Mail\RecipientKey;
use Illuminate\Support\Facades\Route;

Route::get('me', [MeController::class, 'token'])->name('me');

// Invitations (task 10): for a script or bot that hands them out. Access invitations only (ADR-0030), with
// the limit of the interface.
Route::post('invitations', [InvitationController::class, 'store'])->middleware(['can:invitations.create', 'throttle:30,1,api.invitations.store'])
    ->middleware(LimitRequestBody::ALIAS.':'.RecipientKey::BODY_LIMIT)->defaults('audited', true)->name('invitations.store');
Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])->whereNumber('invitation')
    ->middleware('can:invitations.revoke')->defaults('audited', true)->name('invitations.destroy');

// Satellites (task 18, Spec 16.2): the token of a satellite and nothing else
// calls these (`satellite.execute`; a user's token never carries it). They sit
// on the token path, with a limit of their own on failed token checks per
// source address (App\Http\Middleware\LimitSatelliteAuthFailures). The heartbeat
// and the fetch are routine and write no audit entry (tests/Support/Routes.php);
// a result does: every job that ends is in the log.
Route::post('satellite/heartbeat', HeartbeatController::class)->middleware('can:satellite.execute')->name('satellite.heartbeat');
Route::post('satellite/jobs/claim', ClaimJobController::class)->middleware('can:satellite.execute')->name('satellite.jobs.claim');
Route::post('satellite/jobs/{job}/result', SubmitResultController::class)->whereNumber('job')
    // The result may weigh 256 KiB (SubmitResultController::MAX_RESULT_BYTES) plus its frame: more than the 64 KiB of the other API routes.
    ->middleware(['limit.body:270000', 'can:satellite.execute'])->defaults('audited', true)->name('satellite.jobs.result');
// The folders of a scan (task 18a): up to 500 entries, and so the one route with a body limit of
// 1 MiB (the rest of the API keeps 64 KiB; tests/Feature/Security/RouteInventoryTest.php lists the
// exceptions). Not audited: a scan sends dozens of batches, and the job it belongs to is logged
// when it ends (tests/Support/Routes.php).
Route::post('satellite/jobs/{job}/index-batch', IndexBatchController::class)->whereNumber('job')
    ->middleware(['limit.body:1048576', 'can:satellite.execute'])->name('satellite.jobs.index_batch');

// The catalogue for tools (task 21): the media shares the owner of the token sees and one level of a share, cut to
// what the grant gate shows that account.
Route::get('catalog/shares', [CatalogController::class, 'shares'])->middleware('can:catalog.browse')->name('catalog.shares');
Route::get('catalog/shares/{share}/level', [CatalogController::class, 'level'])->whereNumber('share')->middleware('can:catalog.browse')->name('catalog.level');
// The shares with key figures (task 21a): the friend's list, for tools; no visit is noted.
Route::get('catalog/share-summary', ShareSummaryController::class)->middleware('can:catalog.browse')->name('catalog.share_summary');
