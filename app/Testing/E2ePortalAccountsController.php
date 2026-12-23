<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Testing;

use App\Http\Controllers\Controller;
use App\Identity\Identity;
use App\Identity\LoginMethod;
use App\Models\User;
use App\Runtime\E2eImage;
use Illuminate\Http\JsonResponse;

/**
 * Removes the accounts the header portal specs made. Every person of those
 * specs has a header identity whose subject starts with `e2e-`; the accounts
 * of the fixtures (`/_testing/login/{role}`) have no such identity and stay.
 * Without this the accounts would stay in the list of the users page and
 * count against the tab stops its UI gate allows.
 *
 * Part of the e2e image only (see App\Runtime\E2eImage); the marker is checked
 * again here.
 */
final class E2ePortalAccountsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        abort_unless(E2eImage::enabled(), 404);

        $ids = Identity::query()
            ->where('method', LoginMethod::Header->value)
            ->where('subject', 'like', 'e2e-%')
            ->pluck('user_id');
        $removed = User::query()->whereIn('id', $ids)->delete();

        return response()->json(['removed' => $removed], 200, ['Cache-Control' => 'no-store, private']);
    }
}
