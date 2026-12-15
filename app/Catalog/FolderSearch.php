<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\Authorization\Authorizer;
use App\Authorization\Permission;
use App\Indexing\FolderIndex;
use App\Indexing\FragmentTooShort;
use App\MediaShares\MediaShare;
use App\Models\User;

/**
 * The folders of a whole media share whose name holds a fragment (task 21):
 * the trigram index of the folder index, so it serves a share of tens of
 * thousands of folders. For the people who keep the rules only
 * (`grants.manage`): a friend finds nothing of the share this way. What a
 * search may show still goes through GrantGate::scopeVisible().
 */
final class FolderSearch
{
    public function __construct(
        private readonly GrantGate $gate,
        private readonly Authorizer $authorizer,
        private readonly GrantRules $rules,
    ) {}

    /**
     * @return list<SearchHit>
     *
     * @throws SearchNotAllowed
     * @throws FragmentTooShort
     */
    public function search(User $user, MediaShare $share, string $fragment, int $limit = 50): array
    {
        if (! $this->authorizer->allows($user, $user->currentAccessToken(), Permission::GrantsManage)->allowed) {
            throw new SearchNotAllowed;
        }

        $matching = FolderIndex::nameContains((int) $share->getKey(), $fragment);
        $visible = $this->gate->scopeVisible(FolderIndex::query(), $user, $share)
            ->where('folder_index.path', '<>', '')
            ->mergeConstraintsFrom($matching)
            ->orderByRaw('folder_index.path collate "C"')
            ->limit(max(1, min(100, $limit)));

        $rows = $visible->get();
        $states = $this->rules->statesFor($share, array_values(array_map(fn (FolderIndex $row) => $row->path, $rows->all())));

        $hits = [];
        foreach ($rows as $row) {
            $hits[] = new SearchHit($row->path, $row->name, (int) $row->size_bytes, $states[$row->path]);
        }

        return $hits;
    }
}
