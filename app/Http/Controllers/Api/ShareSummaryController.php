<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Catalog\Attributes\CatalogAccess;
use App\Catalog\FriendShareSummary;
use App\Catalog\ShareRow;
use App\Http\Controllers\Controller;
use App\Models\User;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The shares with key figures for tools (task 21a, token path,
 * `catalog.browse`): the list the friend's page shows, cut to what the grant
 * gate shows the owner of the token. A tool reading it does not count as a
 * visit: "new since your last visit" stays the person's own.
 */
final class ShareSummaryController extends Controller
{
    public function __construct(private readonly FriendShareSummary $summary) {}

    /**
     * List the media shares you see, with key figures.
     *
     * One row per media share the owner of the token sees: how many folders
     * are shared at its top level (`folder_count`, folders, not titles), their
     * total size, who may see them (`everyone` or `only_you`), how many folders
     * are new since the owner's last visit to the page, when something changed
     * last, and the quality (`null` until the Plex assignment, 0.2.0). Every
     * figure counts only folders the owner may see. `plex_url` is the link into
     * the Plex library the share was made from, at app.plex.tv, and `null` for a
     * share made by hand or while the identifier of the server is not known; it
     * holds no address of the server. Needs `catalog.browse`.
     */
    #[Endpoint(operationId: 'catalog.share_summary')]
    #[QueryParameter('q', 'Only shares whose name, or the name of a shared top level folder, contains this text', required: false, type: 'string', example: 'dark')]
    #[Response(200, 'The shares the owner sees, with the sum of the rows', examples: [[
        'shares' => [['id' => 1, 'name' => 'Series', 'content_kind' => 'series', 'folder_count' => 12, 'total_size_bytes' => 1500000000, 'scope' => 'everyone', 'new_since_last_visit' => 2, 'last_changed_at' => '2026-12-01T10:00:00+00:00', 'quality' => null, 'plex_url' => 'https://app.plex.tv/desktop/#!/media/0123456789abcdef0123456789abcdef01234567/com.plexapp.plugins.library?source=2']],
        'totals' => ['folder_count' => 12, 'total_size_bytes' => 1500000000, 'new_since_last_visit' => 2],
    ]])]
    #[Response(403, 'The token or its owner lacks catalog.browse')]
    #[CatalogAccess]
    public function __invoke(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $search = $request->query('q');
        $rows = $this->summary->for($user, is_string($search) ? $search : null);

        return response()->json([
            'shares' => array_map(fn (ShareRow $row) => $row->toArray(), $rows),
            'totals' => FriendShareSummary::totals($rows),
        ]);
    }
}
