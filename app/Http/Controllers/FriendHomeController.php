<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Catalog\Attributes\CatalogAccess;
use App\Catalog\FriendShareSummary;
use App\Catalog\ShareRow;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The friend's home (Friend-Home.dc.html, `catalog.browse`): what is shared
 * (task 21a, FriendShareSummary: one row per share with key figures, cut to
 * what the grant gate shows) and the own tokens, by name only.
 *
 * Opening the list is the visit: the figures of "new since your last visit"
 * are made first, then the visit is noted. The prop `shares` is lazy, so a
 * partial reload that asks for something else (the search asks only for
 * `matches`) neither counts nor resets anything.
 */
final class FriendHomeController extends Controller
{
    /** How many of the own tokens the home lists; the token page has all. */
    public const TOKENS_SHOWN = 5;

    public function __construct(private readonly FriendShareSummary $summary) {}

    #[CatalogAccess]
    public function __invoke(Request $request, #[CurrentUser] User $user): Response
    {
        /** @var list<ShareRow>|null $rows */
        $rows = null;
        $made = function () use (&$rows, $user): array {
            if ($rows === null) {
                $rows = $this->summary->for($user);
                $this->summary->markVisited($user, $rows);
            }

            return $rows;
        };
        $search = $request->query('q');

        $tokens = PersonalAccessToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->orderByDesc('id')
            ->get(['id', 'name', 'expires_at']);

        return Inertia::render('friend/Home', [
            'tokens' => $tokens->take(self::TOKENS_SHOWN)->map(fn (PersonalAccessToken $token) => [
                'id' => (int) $token->getKey(),
                'name' => (string) $token->getAttribute('name'),
                'expires_at' => $token->expires_at?->toIso8601String(),
            ])->values()->all(),
            'tokens_total' => $tokens->count(),
            'shares' => fn () => array_map(fn (ShareRow $row) => $row->toArray(), $made()),
            // The ids of the shares a search matches (their names, and the names of their shared top level
            // folders); the page keeps the figures of its first load, so a search never resets "new".
            'matches' => Inertia::optional(fn () => array_map(fn (ShareRow $row) => $row->id, $this->summary->for($user, is_string($search) ? $search : null))),
        ]);
    }
}
