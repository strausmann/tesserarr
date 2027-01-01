<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| App API under /api/v1/app for the web interface (middleware group
| "session-api": session cookie, X-Requested-With: tesserarr, CSRF token),
| central role only. A bearer token is never read here (ADR-0007). A route
| that changes something carries ->defaults('audited', true).
*/

use App\Http\Controllers\Api\App\CatalogController;
use App\Http\Controllers\Api\App\ConnectionController;
use App\Http\Controllers\Api\App\FactorResetController;
use App\Http\Controllers\Api\App\GrantController;
use App\Http\Controllers\Api\App\InvitationController;
use App\Http\Controllers\Api\App\PlexLibraryController;
use App\Http\Controllers\Api\App\PlexShareProposalController;
use App\Http\Controllers\Api\App\SatelliteController;
use App\Http\Controllers\Api\App\ShareIndexController;
use App\Http\Controllers\Api\App\TokenController;
use App\Http\Controllers\Api\App\UserController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Ui\CollapsedSectionController;
use App\Http\Middleware\LimitRequestBody;
use App\Mail\RecipientKey;
use Illuminate\Support\Facades\Route;

Route::get('me', [MeController::class, 'app'])->name('me');
Route::put('me/ui/collapsed', CollapsedSectionController::class)->name('me.ui.collapsed');

Route::get('users/{user}', [UserController::class, 'show'])->middleware('can:users.view')->name('users.show');
// The last resort of Spec 9.3 (task 12): remove a second factor of another
// account together with a recovery invitation for it; the link is in the
// answer once, like an issued invitation.
Route::post('users/{user}/factors/reset', [FactorResetController::class, 'store'])
    ->middleware(['can:users.manage', 'throttle:30,1,users.factors.reset', 'confirmed:reset_factors'])->defaults('audited', true)->name('users.factors.reset');

// API tokens (task 9). Issuing needs a fresh second factor for exactly that
// (ConfirmationProof, task 11; it replaces the password confirmation of K13).
Route::post('tokens', [TokenController::class, 'store'])
    ->middleware(['can:tokens.manage_own', 'throttle:20,1,issue-token', 'confirmed:issue_token'])
    ->defaults('audited', true)->name('tokens.store');
// Revoking an own token is self-service: possible also after tokens.manage_own was taken away.
Route::delete('tokens/{token}', [TokenController::class, 'destroy'])->whereNumber('token')
    ->defaults('audited', true)->name('tokens.destroy');
Route::delete('admin/tokens/{token}', [TokenController::class, 'destroyAny'])->whereNumber('token')
    ->middleware('can:tokens.manage_all')->defaults('audited', true)->name('admin.tokens.destroy');

// Invitations (task 10): the dialog of the user list issues access
// invitations, the user detail a recovery invitation (`user`, which also
// needs users.manage, every permission of that account and a fresh
// `recovery_link` proof, which the controller uses up (ADR-0030).
Route::post('invitations', [InvitationController::class, 'store'])
    ->middleware(['can:invitations.create', 'throttle:30,1,invitations.store'])->middleware(LimitRequestBody::ALIAS.':'.RecipientKey::BODY_LIMIT)->defaults('audited', true)->name('invitations.store');
Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])->whereNumber('invitation')
    ->middleware('can:invitations.revoke')->defaults('audited', true)->name('invitations.destroy');

// Satellites (task 18): register (the token is in the answer once, behind a
// fresh second factor like any API token), send a probe job, revoke.
Route::post('satellites', [SatelliteController::class, 'store'])
    ->middleware(['can:satellites.manage', 'throttle:20,1,issue-token', 'confirmed:issue_token'])->defaults('audited', true)->name('satellites.store');
Route::post('satellites/{satellite}/probe', [SatelliteController::class, 'probe'])->whereNumber('satellite')
    ->middleware(['can:satellites.manage', 'throttle:30,1,satellites.probe'])->defaults('audited', true)->name('satellites.probe');
Route::delete('satellites/{satellite}', [SatelliteController::class, 'destroy'])->whereNumber('satellite')
    ->middleware('can:satellites.manage')->defaults('audited', true)->name('satellites.destroy');

// Connections (task 19): test one, and sign a Plex connection in with plex.tv (a PIN; the token is stored, never returned).
Route::post('connections/test', [ConnectionController::class, 'testDraft'])
    ->middleware(['can:connections.manage', 'throttle:30,1,connection-test'])->defaults('audited', true)->name('connections.test_draft');
// "Alle testen" of the status page: one queued run that tests every connection in turn; a second request meets the lock (409).
Route::post('connections/test-all', [ConnectionController::class, 'testAll'])
    ->middleware(['can:connections.manage', 'throttle:6,1,connections.test_all'])->defaults('audited', true)->name('connections.test_all');
Route::post('connections/{connection}/test', [ConnectionController::class, 'test'])->where('connection', '[a-z0-9-]+')
    ->middleware(['can:connections.manage', 'throttle:30,1,connection-test'])->defaults('audited', true)->name('connections.test');
// The folders of a Syncthing connection (P14): read-only, its own request, the counter is its own (ADR-0024).
Route::get('connections/{connection}/folders', [ConnectionController::class, 'folders'])->where('connection', '[a-z0-9-]+')
    ->middleware(['can:connections.view', 'throttle:20,1,connections.folders'])->name('connections.folders');
Route::post('connections/{connection}/plex/pin', [ConnectionController::class, 'startPin'])->where('connection', '[a-z0-9-]+')
    ->middleware(['can:connections.manage', 'throttle:10,1,connections.plex.pin'])->name('connections.plex.pin');
Route::post('connections/{connection}/plex/pin/{pin}/poll', [ConnectionController::class, 'pollPin'])->where('connection', '[a-z0-9-]+')->whereNumber('pin')
    ->middleware(['can:connections.manage', 'throttle:60,1,connections.plex.poll'])->defaults('audited', true)->name('connections.plex.poll');

// Media shares from the libraries of a Plex server (task 22b). The proposal asks Plex, so each server and each call is limited; the check
// runs while a path is typed (debounced to 400 ms: up to about 150 calls a minute) and only reads; the creation takes up to 50 rows
// with two paths of 4096 bytes each (512 KiB) and the check up to 100 rows (1 MiB).
Route::get('media-shares/plex/{slug}', [PlexShareProposalController::class, 'show'])->where('slug', '[a-z0-9-]+')
    ->middleware(['can:shares.manage', 'throttle:30,1,media-shares.plex.show'])->name('media-shares.plex.show');
Route::post('media-shares/plex/{slug}/check', [PlexShareProposalController::class, 'check'])->where('slug', '[a-z0-9-]+')
    ->middleware(['can:shares.manage', 'throttle:180,1,media-shares.plex.check', 'limit.body:1048576'])->name('media-shares.plex.check');
Route::post('media-shares/plex/{slug}/import', [PlexShareProposalController::class, 'store'])->where('slug', '[a-z0-9-]+')
    ->middleware(['can:shares.manage', 'throttle:30,1,media-shares.plex.store', 'limit.body:524288'])->defaults('audited', true)->name('media-shares.plex.store');
Route::delete('media-shares/plex/{slug}/prefixes/{prefix}', [PlexShareProposalController::class, 'forget'])->where('slug', '[a-z0-9-]+')->whereNumber('prefix')
    ->middleware(['can:shares.manage', 'throttle:30,1,media-shares.plex.prefixes.destroy'])->defaults('audited', true)->name('media-shares.plex.prefixes.destroy');

// The catalogue (task 21): one level of a media share and the Plex libraries, for anybody who may browse, cut to what
// the grant gate shows the account; the search of a whole share and the folder rescan are for those who keep the rules.
Route::get('catalog/shares/{share}/level', [CatalogController::class, 'level'])->whereNumber('share')->middleware('can:catalog.browse')->name('catalog.level');
// The search behind the magnifier of the phone: folder names over every share the account sees, cut by the grant gate.
Route::get('catalog/search', [CatalogController::class, 'find'])->middleware(['can:catalog.browse', 'throttle:60,1,catalog.search'])->name('catalog.search');
Route::get('catalog/plex-libraries', PlexLibraryController::class)->middleware(['can:catalog.browse', 'throttle:30,1,catalog.plex'])->name('catalog.plex');
Route::get('shares/{share}/folders/search', [CatalogController::class, 'search'])->whereNumber('share')->middleware(['can:grants.manage', 'throttle:60,1,shares.search'])->name('shares.search');
// Reads one folder of the share again in full (a long run: the page waits for it).
Route::post('shares/{share}/rescan', [ShareIndexController::class, 'rescan'])->whereNumber('share')->middleware(['can:grants.manage', 'throttle:10,1,shares.rescan'])->defaults('audited', true)->name('shares.rescan');
// The rules of a share: the list, the bulk action (up to 500 paths of 2 KiB: the body limit is raised for it) and the removal of one.
Route::get('shares/{share}/grants', [GrantController::class, 'index'])->whereNumber('share')->middleware(['can:grants.manage', 'throttle:60,1,shares.grants.index'])->name('shares.grants.index');
Route::post('shares/{share}/grants/bulk', [GrantController::class, 'bulk'])->whereNumber('share')->middleware(['can:grants.manage', 'throttle:30,1,shares.grants.bulk', 'limit.body:1150000'])->defaults('audited', true)->name('shares.grants.bulk');
Route::post('grants/{grant}/reactivate', [GrantController::class, 'reactivate'])->whereNumber('grant')->middleware(['can:grants.manage', 'throttle:60,1,grants.reactivate'])->defaults('audited', true)->name('grants.reactivate');
Route::delete('grants/{grant}', [GrantController::class, 'destroy'])->whereNumber('grant')->middleware(['can:grants.manage', 'throttle:60,1,grants.destroy'])->defaults('audited', true)->name('grants.destroy');
