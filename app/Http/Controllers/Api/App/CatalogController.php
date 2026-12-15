<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Authorization\Authorizer;
use App\Authorization\Permission;
use App\Catalog\Attributes\CatalogAccess;
use App\Catalog\FolderSearch;
use App\Catalog\LevelBrowser;
use App\Catalog\SearchHit;
use App\Http\Controllers\Concerns\RespondsWithLevels;
use App\Http\Controllers\Controller;
use App\Indexing\FolderIndex;
use App\Indexing\FragmentTooShort;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The catalogue of the interface (task 21, session path): one level of a
 * media share and the search over a whole share. The level needs
 * `catalog.browse` and is cut to what the grant gate lets the account see; the
 * search needs `grants.manage`. The level of an account that keeps the rules
 * carries the state of the rules on each folder.
 */
final class CatalogController extends Controller
{
    use RespondsWithLevels;

    public function __construct(
        private readonly LevelBrowser $browser,
        private readonly FolderSearch $search,
        private readonly Authorizer $authorizer,
    ) {}

    #[CatalogAccess]
    public function level(Request $request, int $share, #[CurrentUser] User $user): JsonResponse
    {
        $keeper = $this->authorizer->allows($user, $user->currentAccessToken(), Permission::GrantsManage)->allowed;

        return $this->levelResponse($this->browser, $request, $share, $user, $keeper);
    }

    #[CatalogAccess]
    public function search(Request $request, int $share, #[CurrentUser] User $user): JsonResponse
    {
        $valid = $request->validate(['q' => ['required', 'string', 'max:100']]);
        $model = MediaShare::query()->findOrFail($share);

        try {
            $hits = $this->search->search($user, $model, (string) $valid['q']);
        } catch (FragmentTooShort) {
            return response()->json(['error' => 'fragment_too_short', 'min' => FolderIndex::MIN_SEARCH_FRAGMENT], 422);
        }

        return response()->json(['hits' => array_map(fn (SearchHit $hit) => $hit->toArray(), $hits)]);
    }
}
