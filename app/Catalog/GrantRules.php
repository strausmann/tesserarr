<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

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
     * @param  list<string>  $paths
     * @param  string|null  $parent  the folder all of $paths are the children of, when they are: one prefix query instead of one per path
     * @return array<string, array{state: 'none'|'all'|'users'|'partial', users: list<string>}>
     */
    public function statesFor(MediaShare $share, array $paths, ?string $parent = null): array
    {
        if ($paths === []) {
            return [];
        }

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
            ->where(function (Builder $query) use ($above, $paths, $parent): void {
                $query->whereIn('relative_path', array_values(array_unique($above)));
                if ($parent !== null) {
                    $query->orWhereRaw('starts_with(relative_path, ?)', [$parent === '' ? '' : $parent.'/']);

                    return;
                }
                foreach ($paths as $path) {
                    $query->orWhereRaw('starts_with(relative_path, ?)', [$path.'/']);
                }
            })
            ->with('user:id,username')
            ->get(['id', 'user_id', 'relative_path']);

        $states = [];
        foreach ($paths as $path) {
            $all = false;
            $users = [];
            $inside = false;
            foreach ($rules as $rule) {
                $rulePath = $rule->relative_path;
                if ($rulePath === '' || $path === $rulePath || str_starts_with($path, $rulePath.'/')) {
                    if ($rule->user_id === null) {
                        $all = true;
                    } else {
                        $users[(int) $rule->user_id] = (string) $rule->user?->username;
                    }
                } elseif ($path === '' || str_starts_with($rulePath, $path.'/')) {
                    $inside = true;
                }
            }
            $names = array_values($users);
            sort($names);
            $states[$path] = $all
                ? ['state' => 'all', 'users' => []]
                : ['state' => $names !== [] ? 'users' : ($inside ? 'partial' : 'none'), 'users' => $names];
        }

        return $states;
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
