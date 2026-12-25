<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\Indexing\FolderIndex;
use App\Indexing\FragmentTooShort;
use App\Models\User;

/**
 * The search behind the magnifier of the catalogue on a phone (Catalog-Phone.dc.html): the folders whose name holds a
 * fragment, over every media share the account sees. Every share goes through the grant gate (`visibleShares` for
 * the shares, `scopeVisible` for the folders), so an account finds exactly what it would find by browsing and never
 * a name it may not see. It is not the search of the rule keepers (FolderSearch), which looks into one share and
 * shows the state of the rules.
 */
final class CatalogSearch
{
    public const LIMIT = 50;

    public function __construct(private readonly GrantGate $gate) {}

    /**
     * At most LIMIT hits; `truncated` says that more folders match than are answered. The search asks for one hit
     * more than the limit to know that.
     *
     * @return array{hits: list<CatalogHit>, truncated: bool}
     *
     * @throws FragmentTooShort
     */
    public function search(User $user, string $fragment): array
    {
        $hits = [];
        foreach ($this->gate->visibleShares($user) as $share) {
            $room = self::LIMIT + 1 - count($hits);
            if ($room <= 0) {
                break;
            }
            $matching = FolderIndex::nameContains((int) $share->getKey(), $fragment);
            $rows = $this->gate->scopeVisible(FolderIndex::query(), $user, $share)
                ->where('folder_index.path', '<>', '')
                ->mergeConstraintsFrom($matching)
                ->orderByRaw('folder_index.path collate "C"')
                ->limit($room)
                ->get();

            foreach ($rows as $row) {
                $hits[] = new CatalogHit(
                    (int) $share->getKey(),
                    $share->name,
                    $row->path,
                    $row->name,
                    $row->getAttribute('visibility') === 'full' ? (int) $row->size_bytes : null,
                );
            }
        }

        return ['hits' => array_slice($hits, 0, self::LIMIT), 'truncated' => count($hits) > self::LIMIT];
    }
}
