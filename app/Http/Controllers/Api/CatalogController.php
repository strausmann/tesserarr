<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Catalog\Attributes\CatalogAccess;
use App\Catalog\GrantGate;
use App\Catalog\LevelBrowser;
use App\Http\Controllers\Concerns\RespondsWithLevels;
use App\Http\Controllers\Controller;
use App\MediaShares\MediaShare;
use App\Models\User;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The catalogue for tools (task 21, token path, `catalog.browse`): the media
 * shares the token's owner sees and one level of a share, page by page. Cut
 * to what the grant gate lets that account see, like the page of the
 * interface; a token never sees more than its owner.
 */
final class CatalogController extends Controller
{
    use RespondsWithLevels;

    public function __construct(private readonly GrantGate $gate, private readonly LevelBrowser $browser) {}

    /**
     * List the media shares you see.
     *
     * The media shares in which at least one folder is open to the owner of
     * the token: by a grant rule, or all of them for an owner who sees
     * everything. Needs `catalog.browse`. A token never sees more than its owner.
     */
    #[Endpoint(operationId: 'catalog.shares')]
    #[Response(200, 'The media shares the owner sees', examples: [['shares' => [['id' => 1, 'name' => 'Series']]]])]
    #[Response(403, 'The token or its owner lacks catalog.browse')]
    #[CatalogAccess]
    public function shares(#[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['shares' => array_map(fn (MediaShare $share) => ['id' => $share->id, 'name' => $share->name], $this->gate->visibleShares($user))]);
    }

    /**
     * Read one folder level of a media share.
     *
     * The folders directly below `path` (the whole share when it is left
     * out), 50 to a page, cut to what the owner of the token may see. A folder
     * the owner sees by name only (it leads to a granted one) has no size and
     * no counts. Page with `next_cursor`; jump to an initial letter with
     * `starts_with`. Needs `catalog.browse`.
     */
    #[Endpoint(operationId: 'catalog.level')]
    #[PathParameter('share', 'The id of the media share, as `catalog.shares` names it', type: 'integer', example: 1)]
    #[QueryParameter('path', 'The folder, relative to the share; leave it out for the share itself', required: false, type: 'string', example: 'Serien/Alpha')]
    #[QueryParameter('cursor', 'The `next_cursor` or `previous_cursor` of the page before', required: false, type: 'string')]
    #[QueryParameter('sort', 'The order: name (default), size or mtime', required: false, type: 'string', example: 'name')]
    #[QueryParameter('filter', 'Only folders whose name contains this text', required: false, type: 'string', example: 'alp')]
    #[QueryParameter('starts_with', 'Jump to the folders that start with this letter, or # for the rest', required: false, type: 'string', example: 'a')]
    #[Response(200, 'One page of the level', examples: [[
        'entries' => [['name' => 'Alpha', 'path' => 'Serien/Alpha', 'visibility' => 'full', 'size_bytes' => 1500000, 'entry_count' => 3, 'child_folder_count' => 1, 'mtime' => '2026-12-01T10:00:00+00:00', 'rule' => null]],
        'total' => 1, 'next_cursor' => null, 'previous_cursor' => null, 'letters' => ['a'],
        'share' => ['id' => 1, 'name' => 'Series'], 'path' => 'Serien',
    ]])]
    #[Response(403, 'The token or its owner lacks catalog.browse, or the share or folder is not open to the owner (the answer is the same for a folder that does not exist)')]
    #[Response(422, 'The cursor is not one this level issued, or a parameter is out of range')]
    #[CatalogAccess]
    public function level(Request $request, int $share, #[CurrentUser] User $user): JsonResponse
    {
        return $this->levelResponse($this->browser, $request, $share, $user, false);
    }
}
