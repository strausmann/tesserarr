<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Browser tests only. Loaded by App\Runtime\E2eImage::registerRoutes in the
// e2e image; the published image does not contain this file.

use App\Testing\E2eInvitationController;
use App\Testing\E2eLoginController;
use App\Testing\E2ePortalAccountsController;
use App\Testing\E2eSatelliteController;
use App\Testing\E2eWorstCaseController;
use Illuminate\Support\Facades\Route;

// `role` is a name here, not the id the parameter is elsewhere (RoleBoot bounds those to numbers).
Route::get('_testing/login/{role}', E2eLoginController::class)->where('role', '[a-z]+')->name('testing.login');
Route::get('_testing/invitation/{kind}', E2eInvitationController::class)->name('testing.invitation');
Route::get('_testing/portal-accounts/remove', E2ePortalAccountsController::class)->name('testing.portal-accounts');
Route::get('_testing/satellite', E2eSatelliteController::class)->name('testing.satellite');
Route::get('_testing/worst-case', E2eWorstCaseController::class)->name('testing.worst-case');
