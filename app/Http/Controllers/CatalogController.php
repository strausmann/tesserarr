<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\Authorizer;
use App\Authorization\Permission;
use App\Catalog\Attributes\CatalogAccess;
use App\Catalog\GrantGate;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The catalogue page (Catalog.dc.html, task 21): which media shares the
 * account sees. The folders of a share are loaded by the page from the
 * session API (Api\App\CatalogController), one level at a time; this request
 * enters the grant gate once, for the list of shares.
 */
final class CatalogController extends Controller
{
    public function __construct(private readonly GrantGate $gate, private readonly Authorizer $authorizer) {}

    #[CatalogAccess]
    public function index(#[CurrentUser] User $user): Response
    {
        $credential = $user->currentAccessToken();

        return Inertia::render('Catalog', [
            'shares' => array_map(fn (MediaShare $share) => ['id' => $share->id, 'name' => $share->name], $this->gate->visibleShares($user)),
            // What the page offers, not what it may do: the API checks each call again.
            'sees_all' => $this->authorizer->allows($user, $credential, Permission::CatalogViewAll)->allowed,
            'keeps_rules' => $this->authorizer->allows($user, $credential, Permission::GrantsManage)->allowed,
        ]);
    }
}
