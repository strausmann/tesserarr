<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Accounts;

use App\Authorization\Permission;
use App\Catalog\Grant;
use App\Indexing\FolderIndex;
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

        return [
            'sees' => 'rules',
            'truncated' => $rules->count() > self::LIMIT,
            'rules' => array_values($rules->take(self::LIMIT)->map(fn (Grant $rule) => [
                'share_id' => $rule->media_share_id,
                'share' => (string) $rule->share?->name,
                'path' => $rule->relative_path,
                'default' => $rule->user_id === null,
                'folders' => $this->below($rule),
            ])->all()),
        ];
    }

    /** The folders below the folder of a rule. */
    private function below(Grant $rule): int
    {
        $path = $rule->relative_path;

        return FolderIndex::query()->where('media_share_id', $rule->media_share_id)
            ->when($path !== '', fn ($query) => $query->whereRaw('starts_with(path, ?)', [$path.'/']), fn ($query) => $query->where('path', '!=', ''))
            ->count();
    }
}
