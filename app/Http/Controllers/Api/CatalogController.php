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

    #[CatalogAccess]
    public function shares(#[CurrentUser] User $user): JsonResponse
    {
        return response()->json(['shares' => array_map(fn (MediaShare $share) => ['id' => $share->id, 'name' => $share->name], $this->gate->visibleShares($user))]);
    }

    #[CatalogAccess]
    public function level(Request $request, int $share, #[CurrentUser] User $user): JsonResponse
    {
        return $this->levelResponse($this->browser, $request, $share, $user, false);
    }
}
