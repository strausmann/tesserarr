<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\Authorizer;
use App\Authorization\Permission;
use App\Catalog\Attributes\CatalogAccess;
use App\Catalog\GrantGate;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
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
        $seesAll = $this->authorizer->allows($user, $credential, Permission::CatalogViewAll)->allowed;

        return Inertia::render('Catalog', [
            'shares' => array_map(fn (MediaShare $share) => ['id' => $share->id, 'name' => $share->name], $this->gate->visibleShares($user)),
            // What the page offers, not what it may do: the API checks each call again.
            'sees_all' => $seesAll,
            'keeps_rules' => $this->authorizer->allows($user, $credential, Permission::GrantsManage)->allowed,
            'plex' => $this->plex($user, $seesAll),
        ]);
    }

    /**
     * What the page knows of Plex before it reads any library: which servers
     * are connected (from the database, no request to a server) and whether
     * the account may open their pages. The names go only to an account that
     * sees everything (`sees_all`, which also decides whether the page asks
     * for the libraries; the API checks again) or sees connections. The
     * empty state of the page is derived from this and from the libraries
     * answer, never assumed. No second entry into the grant gate: the page
     * enters it once, for the list of shares.
     *
     * @return array{can_open: bool, servers: list<array{slug: string, name: string}>}
     */
    private function plex(User $user, bool $seesAll): array
    {
        $opens = $this->authorizer->allows($user, $user->currentAccessToken(), Permission::ConnectionsView)->allowed;
        if (! $seesAll && ! $opens) {
            return ['can_open' => false, 'servers' => []];
        }

        return [
            'can_open' => $opens,
            'servers' => array_values(Connection::query()->where('kind', ConnectionKind::Plex->value)->orderByRaw('lower(name)')->get(['slug', 'name'])
                ->map(fn (Connection $c) => ['slug' => $c->slug, 'name' => $c->name])->all()),
        ];
    }
}
