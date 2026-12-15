<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Catalog\Attributes\CatalogAccess;
use App\Http\Controllers\Controller;
use App\MediaShares\MediaShare;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The rules page of one media share (Shares.dc.html, task 21, `grants.manage`):
 * the rules, the level browser with its bulk actions, the folder search and
 * the button that has a folder read again. The page carries the share and the
 * accounts a rule can be for (by username); everything else it asks of the
 * session API, which checks `grants.manage` on every call again.
 */
final class GrantController extends Controller
{
    /** The accounts offered in "Für Nutzer"; a server with more accounts than this is told so by the page. */
    private const USERS_LIMIT = 500;

    #[CatalogAccess(reads: false)]
    public function index(int $share): Response
    {
        $model = MediaShare::query()->findOrFail($share);
        $users = User::query()->whereNull('locked_at')->orderByRaw('lower(username)')->limit(self::USERS_LIMIT + 1)->get(['id', 'username']);

        return Inertia::render('admin/Grants', [
            'share' => ['id' => $model->id, 'name' => $model->name],
            'users' => $users->take(self::USERS_LIMIT)->map(fn (User $user) => ['id' => $user->id, 'username' => $user->username])->values()->all(),
            'users_truncated' => $users->count() > self::USERS_LIMIT,
        ]);
    }
}
