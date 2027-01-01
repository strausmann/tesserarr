<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Accounts;

use App\Authorization\Permission;
use App\Catalog\Grant;
use App\Catalog\PathSets;
use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\Models\User;

/**
 * What the page of an account lists under "Media shares it sees"
 * (User-Detail.dc.html), for who keeps the rules (`grants.manage`): the rules
 * that apply to the account, or the fact that it needs none or sees nothing.
 * A list, not a decision: who may open a folder is GrantGate's alone.
 */
final class VisibleGrants
{
    /** The rules listed at most; more are on the page of the share. */
    public const LIMIT = 100;

    /**
     * @return array{sees: 'nothing'|'everything'|'rules', truncated: bool, rules: list<array{share_id: int, share: string, path: string, default: bool, folders: int}>}
     */
    public function of(User $user): array
    {
        $none = ['truncated' => false, 'rules' => []];
        if ($user->locked_at !== null) {
            return ['sees' => 'nothing', ...$none];
        }
        // The account is not the one signed in, so the Authorizer has no credential of it to ask (ADR-0016).
        $held = $user->grantedPermissions();
        if (in_array(Permission::CatalogViewAll, $held, true) || in_array(Permission::GrantsManage, $held, true)) {
            return ['sees' => 'everything', ...$none];
        }
        if (! in_array(Permission::CatalogBrowse, $held, true)) {
            return ['sees' => 'nothing', ...$none];
        }

        $rules = Grant::query()->with('share:id,name')
            ->whereNull('orphaned_at')
            ->where(fn ($who) => $who->whereNull('user_id')->orWhere('user_id', $user->id))
            ->orderBy('media_share_id')->orderBy('relative_path')->orderByRaw('user_id nulls first')
            ->limit(self::LIMIT + 1)->get();

        $truncated = $rules->count() > self::LIMIT;
        $rules = $rules->take(self::LIMIT);
        $below = $this->below(array_values($rules->all()));

        return [
            'sees' => 'rules',
            'truncated' => $truncated,
            'rules' => array_values($rules->map(fn (Grant $rule) => [
                'share_id' => $rule->media_share_id,
                'share' => (string) $rule->share?->name,
                'path' => $rule->relative_path,
                'default' => $rule->user_id === null,
                'folders' => $below[$rule->media_share_id][$rule->relative_path] ?? 0,
            ])->all()),
        ];
    }

    /**
     * The folders below the folder of each rule: one count per depth of the rule folders, not one per rule.
     *
     * @param  list<Grant>  $rules
     * @return array<int, array<array-key, int>> by share id and rule path
     */
    private function below(array $rules): array
    {
        $byDepth = [];
        foreach ($rules as $rule) {
            $byDepth[FolderIndexEntry::depthOf($rule->relative_path)][] = $rule;
        }

        $below = [];
        foreach ($byDepth as $depth => $ofDepth) {
            $shares = array_values(array_unique(array_map(fn (Grant $rule) => $rule->media_share_id, $ofDepth)));
            $query = FolderIndex::query()->whereIn('media_share_id', $shares)->toBase();
            if ($depth === 0) {
                $query->selectRaw("media_share_id, '' as folder, count(*) as folders")->where('path', '<>', '')->groupBy('media_share_id');
            } else {
                $prefix = PathSets::prefix('path');
                $paths = array_map(fn (Grant $rule) => $rule->relative_path, $ofDepth);
                // Grouped by the column of the select list: a second copy of the prefix would be another parameter.
                $query->selectRaw("media_share_id, {$prefix} as folder, count(*) as folders", [$depth])
                    ->where('depth', '>', $depth)
                    ->whereRaw("{$prefix} = any(?::text[])", [$depth, PathSets::textArray($paths)])
                    ->groupByRaw('media_share_id, folder');
            }
            foreach ($query->get() as $row) {
                $below[(int) $row->media_share_id][(string) $row->folder] = (int) $row->folders;
            }
        }

        return $below;
    }
}
