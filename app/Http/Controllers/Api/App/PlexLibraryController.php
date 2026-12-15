<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Catalog\Attributes\CatalogAccess;
use App\Catalog\GrantGate;
use App\Connections\Plex\PlexLibrary;
use App\Connections\Plex\PlexReader;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/**
 * The Plex libraries of the catalogue (task 21), grouped by server. They
 * belong to no media share, so no rule can reach them before libraries are
 * assigned to shares (0.2.0): only an account that sees everything
 * (`catalog.view_all`, decided by the grant gate) gets them. The folders a
 * library points at stay on the server; they are not part of the answer.
 *
 * Each library carries `web_url`, its page in Plex Web (task 22c). The right is the one of the libraries: the link
 * is built from the identifier of the server and the key of the library and holds no address of the server.
 */
final class PlexLibraryController extends Controller
{
    public function __construct(private readonly GrantGate $gate, private readonly PlexReader $plex) {}

    #[CatalogAccess]
    public function __invoke(#[CurrentUser] User $user): JsonResponse
    {
        if (! $this->gate->checkLibraries($user)->allowed) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        $servers = [];
        foreach ($this->plex->byServer() as $group) {
            $servers[] = [
                'connection' => ['id' => $group['connection']->id, 'name' => $group['connection']->name, 'slug' => $group['connection']->slug],
                'libraries' => array_map(fn (PlexLibrary $library) => [
                    'id' => $library->id(),
                    'title' => $library->title,
                    'type' => $library->type,
                    // "Open in Plex" (task 22c): at app.plex.tv, from the identifier the last test read; null while there is none.
                    'web_url' => $group['connection']->plexLibraryLink($library->key),
                ], $group['libraries']),
                'error' => $group['error'],
            ];
        }

        return response()->json(['servers' => $servers]);
    }
}
