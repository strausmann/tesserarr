<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Catalog\FolderNotVisible;
use App\Catalog\InvalidCursor;
use App\Catalog\LevelBrowser;
use App\Indexing\InvalidIndexEntry;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The answer of one level of a media share (task 21), the same for the
 * session API of the page and the token API: the query is checked, the level
 * comes from LevelBrowser (one entry into the gate), and the refusals have
 * one voice. A share that does not exist, a folder that does not exist and a
 * folder the account does not see all answer 403 `forbidden`: the answer must
 * not tell which shares and folders there are.
 */
trait RespondsWithLevels
{
    private function levelResponse(LevelBrowser $browser, Request $request, int $shareId, User $user, bool $withRules): JsonResponse
    {
        $valid = $request->validate([
            'path' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:4700'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.LevelBrowser::MAX_PER_PAGE],
            'sort' => ['sometimes', 'in:'.implode(',', LevelBrowser::SORTS)],
            'filter' => ['sometimes', 'nullable', 'string', 'max:100', 'not_regex:/\x00/'],
            'starts_with' => ['sometimes', 'nullable', 'regex:/^[A-Za-z#]\z/'],
        ]);

        $path = is_string($valid['path'] ?? null) ? $valid['path'] : '';
        $cursor = is_string($valid['cursor'] ?? null) ? $valid['cursor'] : null;
        $sort = is_string($valid['sort'] ?? null) ? $valid['sort'] : 'name';

        // What is asked is checked before the share is looked up: a share that does not exist and one that is not
        // granted answer bad input the same.
        try {
            $browser::assertInput($path, $cursor, $sort);
        } catch (InvalidCursor) {
            return response()->json(['error' => 'invalid_cursor'], 422);
        } catch (InvalidIndexEntry) {
            return response()->json(['error' => 'invalid_path'], 422);
        }

        $share = MediaShare::query()->find($shareId);
        if ($share === null) {
            return self::forbidden();
        }

        try {
            $page = $browser->page(
                $user,
                $share,
                $path,
                $cursor,
                (int) ($valid['per_page'] ?? 50),
                $sort,
                is_string($valid['filter'] ?? null) ? $valid['filter'] : null,
                is_string($valid['starts_with'] ?? null) ? strtolower($valid['starts_with']) : null,
                $withRules,
            );
        } catch (FolderNotVisible) {
            return self::forbidden();
        } catch (InvalidCursor) {
            return response()->json(['error' => 'invalid_cursor'], 422);
        } catch (InvalidIndexEntry) {
            return response()->json(['error' => 'invalid_path'], 422);
        }

        return response()->json([...$page->toArray(), 'share' => ['id' => $share->id, 'name' => $share->name], 'path' => $path]);
    }

    private static function forbidden(): JsonResponse
    {
        return response()->json(['error' => 'forbidden'], 403);
    }
}
