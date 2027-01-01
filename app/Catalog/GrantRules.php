<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\Indexing\FolderIndexEntry;
use App\MediaShares\MediaShare;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the rules of a media share say, for the people who keep them
 * (`grants.manage`): the list of rules, and the state of the rules on some
 * folders. It decides nothing about what anybody sees; that is GrantGate.
 */
final class GrantRules
{
    /**
     * The state of the rules on each of $paths: `all` (a default grant covers
     * the folder), `users` (individual grants cover it; their usernames), `partial`
     * (nothing covers it, but something inside is granted) or `none`.
     *
     * Only the rules on the folders and above them are read; whether something
     * inside is granted is answered by the database, once per depth of $paths.
     * So the work does not grow with the rules of the share below a folder.
     *
     * @param  list<string>  $paths
     * @return array<string, array{state: 'none'|'all'|'users'|'partial', users: list<string>}>
     */
    public function statesFor(MediaShare $share, array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        $lines = [];
        foreach ($paths as $path) {
            $line = [''];
            $walked = '';
            foreach ($path === '' ? [] : explode('/', $path) as $segment) {
                $walked = $walked === '' ? $segment : $walked.'/'.$segment;
                $line[] = $walked;
            }
            $lines[$path] = $line;
        }

        $covering = Grant::query()
            ->where('media_share_id', $share->getKey())
            ->whereNull('orphaned_at')
            ->whereRaw('relative_path = any(?::text[])', [PathSets::textArray(array_values(array_unique(array_merge(...array_values($lines)))))])
            ->with('user:id,username')
            ->get(['id', 'user_id', 'relative_path'])
            ->groupBy('relative_path');

        $inside = $this->grantedInside($share, $paths);

        $states = [];
        foreach ($paths as $path) {
            $all = false;
            $users = [];
            foreach ($lines[$path] as $line) {
                foreach ($covering->get($line) ?? [] as $rule) {
                    if ($rule->user_id === null) {
                        $all = true;
                    } else {
                        $users[(int) $rule->user_id] = (string) $rule->user?->username;
                    }
                }
            }
            $names = array_values($users);
            sort($names);
            $states[$path] = $all
                ? ['state' => 'all', 'users' => []]
                : ['state' => $names !== [] ? 'users' : (isset($inside[$path]) ? 'partial' : 'none'), 'users' => $names];
        }

        return $states;
    }

    /**
     * Which of $paths have a rule strictly inside.
     *
     * @param  list<string>  $paths
     * @return array<array-key, true>
     */
    private function grantedInside(MediaShare $share, array $paths): array
    {
        $byDepth = [];
        foreach ($paths as $path) {
            $byDepth[FolderIndexEntry::depthOf($path)][] = $path;
        }

        $inside = [];
        foreach ($byDepth as $depth => $ofDepth) {
            $rules = Grant::query()->where('media_share_id', $share->getKey())->whereNull('orphaned_at')->toBase();
            if ($depth === 0) {
                if ($rules->where('relative_path', '<>', '')->exists()) {
                    $inside[''] = true;
                }

                continue;
            }
            $prefix = PathSets::prefix('relative_path');
            $found = $rules
                ->selectRaw("distinct {$prefix} as folder", [$depth])
                ->whereRaw("cardinality(string_to_array(relative_path, '/')) > ?", [$depth])
                ->whereRaw("{$prefix} = any(?::text[])", [$depth, PathSets::textArray($ofDepth)])
                ->pluck('folder');
            foreach ($found as $folder) {
                $inside[(string) $folder] = true;
            }
        }

        return $inside;
    }

    /**
     * The rules that still cover each of $paths for the audience of a revoke:
     * the account's own rules and the default grants when $userId is set, the
     * default grants alone when it is not. For each path the most specific one
     * (the deepest), or nothing.
     *
     * @param  list<string>  $paths
     * @return list<array{path: string, via_path: string, via_audience: 'all'|'user'}>
     */
    public function coveredAfterRevoke(MediaShare $share, array $paths, ?int $userId): array
    {
        $above = [''];
        foreach ($paths as $path) {
            $walked = '';
            foreach ($path === '' ? [] : explode('/', $path) as $segment) {
                $walked = $walked === '' ? $segment : $walked.'/'.$segment;
                $above[] = $walked;
            }
        }

        $rules = Grant::query()
            ->where('media_share_id', $share->getKey())
            ->whereNull('orphaned_at')
            ->where(fn (Builder $who) => $userId === null ? $who->whereNull('user_id') : $who->whereNull('user_id')->orWhere('user_id', $userId))
            ->whereIn('relative_path', array_values(array_unique($above)))
            ->get(['user_id', 'relative_path']);

        $covered = [];
        foreach ($paths as $path) {
            $best = null;
            foreach ($rules as $rule) {
                $rulePath = $rule->relative_path;
                if (($rulePath === '' || $path === $rulePath || str_starts_with($path, $rulePath.'/')) && ($best === null || strlen($rulePath) > strlen($best->relative_path))) {
                    $best = $rule;
                }
            }
            if ($best !== null) {
                $covered[] = ['path' => $path, 'via_path' => $best->relative_path, 'via_audience' => $best->user_id === null ? 'all' : 'user'];
            }
        }

        return $covered;
    }

    /**
     * One page of the rules of a share, by path. A keyset page: $after is the
     * last [path, id] of the page before.
     *
     * @param  array{string, int}|null  $after
     * @return array{rules: list<array<string, mixed>>, total: int, next: array{string, int}|null}
     */
    public function page(MediaShare $share, ?array $after, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $query = Grant::query()->where('media_share_id', $share->getKey());
        $total = (clone $query)->count();

        if ($after !== null) {
            [$path, $id] = $after;
            $query->whereRaw('(relative_path collate "C" > ?::text or (relative_path collate "C" = ?::text and id > ?))', [$path, $path, $id]);
        }

        $rows = $query->orderByRaw('relative_path collate "C"')->orderBy('id')->with(['user:id,username,locked_at', 'creator:id,username'])->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        $rules = [];
        foreach ($rows as $rule) {
            $rules[] = [
                'id' => $rule->id,
                'path' => $rule->relative_path,
                'audience' => $rule->user_id === null ? 'all' : 'user',
                'username' => $rule->user?->username,
                'created_by' => $rule->creator?->username,
                'created_at' => $rule->created_at?->toIso8601String(),
                'orphaned' => $rule->orphaned_at !== null,
                // A locked account sees nothing, whatever its rules say: the rule is listed, but marked.
                'user_locked' => $rule->user?->locked_at !== null,
            ];
        }

        $last = $rows->last();

        return ['rules' => $rules, 'total' => $total, 'next' => $more && $last !== null ? [$last->relative_path, $last->id] : null];
    }
}
