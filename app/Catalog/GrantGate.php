<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\Authorization\AuthorizationDecision;
use App\Authorization\Authorizer;
use App\Authorization\Permission;
use App\Indexing\FolderIndexEntry;
use App\Indexing\InvalidIndexEntry;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The one grant check (task 21, Spec 16.17): who may see which folder of a
 * media share. Nothing else in the application decides that; a controller
 * reaches the folders only through LevelBrowser, FolderSearch or this class,
 * and tests/Feature/Catalog/GrantGateCallersTest.php counts the entries.
 *
 * Entries, one rule set:
 *  - check(): may the account open this folder, and which rule says so;
 *  - visibleChildren(): of these names below a folder, which does the account
 *    see, and how (`full` or `path`);
 *  - scopeVisible(): the same rule as a restriction on `folder_index`, so that
 *    paging, totals and sums run on what the account sees, not on everything;
 *  - visibleShares() and checkLibraries(): which shares the account sees at
 *    all, and whether it sees the Plex libraries (no share, no rule: view_all).
 * All three derive from the same rules (rulesFor) and the same cases: a locked
 * account sees nothing, `catalog.view_all` and `grants.manage` see everything
 * (the second to keep the rules), everybody else sees what a rule covers.
 *
 * A folder is covered by a rule when it is the rule's path or lies below it,
 * compared by path segments: a rule for "Series" does not cover "Series2".
 * A folder on the way to a rule is visible by name only (`path`): its size and
 * counts say something about the folders the account may not see, so
 * LevelBrowser shows none.
 *
 * Which of them does the work: every request decides through scopeVisible()
 * (and visibleShares(), checkLibraries()), the SQL. check() and
 * visibleChildren() are the reference of the same rules in PHP: no route calls
 * them. tests/Unit/Catalog/GrantGateTest.php holds the two to each other, and
 * tests/Feature/Catalog/GrantGateHttpTest.php asks the routes, so that a change
 * of the SQL alone fails a request test.
 *
 * Built on the Authorizer (ADR-0016): the view-all and manage cases ask it, with
 * the credential of the request, so a token without the ability does not widen
 * to everything. The class keeps no state between calls.
 */
class GrantGate
{
    /** The restriction of an account that sees nothing of a share. */
    private const NOTHING = 'false';

    private const EPOCH = "'1970-01-01 00:00:00+00'::timestamptz";

    private const LOCKED = 'locked';

    private const NONE = 'none';

    private const ALL = 'all';

    private const RULES = 'rules';

    public function __construct(private readonly Authorizer $authorizer) {}

    public function check(User $user, MediaShare $share, string $relativePath): GrantDecision
    {
        [$kind, $reason] = $this->access($user);
        if ($kind === self::LOCKED) {
            return new GrantDecision(false, GrantDecision::LOCKED_USER);
        }

        // A path that is not clean is matched as no path at all, never as text: "Series/../Secret" is no "Series/…".
        if ($kind === self::NONE || ! self::isClean($relativePath)) {
            return new GrantDecision(false, GrantDecision::NOT_GRANTED);
        }

        if ($kind === self::ALL) {
            return new GrantDecision(true, $reason);
        }

        $best = null;
        foreach ($this->rulesFor($user, $share) as $rule) {
            if (self::covers($rule['path'], $relativePath) && ($best === null || self::moreSpecific($rule, $best))) {
                $best = $rule;
            }
        }

        if ($best === null) {
            return new GrantDecision(false, GrantDecision::NOT_GRANTED);
        }

        return new GrantDecision(true, $best['user_id'] === null ? GrantDecision::DEFAULT_GRANT : GrantDecision::GRANTED, $best['id']);
    }

    /**
     * @param  list<string>  $childNames  the names of the folders directly below $relativePath
     */
    public function visibleChildren(User $user, MediaShare $share, string $relativePath, array $childNames): VisibleChildren
    {
        [$kind] = $this->access($user);
        if (in_array($kind, [self::LOCKED, self::NONE], true) || ! self::isClean($relativePath)) {
            return new VisibleChildren([]);
        }

        $rules = $kind === self::RULES ? $this->rulesFor($user, $share) : [];
        $visible = [];
        foreach ($childNames as $name) {
            if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/')) {
                continue;
            }
            $child = $relativePath === '' ? $name : $relativePath.'/'.$name;

            if ($kind === self::ALL) {
                $visible[$name] = VisibleChildren::FULL;

                continue;
            }
            foreach ($rules as $rule) {
                if (self::covers($rule['path'], $child)) {
                    $visible[$name] = VisibleChildren::FULL;

                    continue 2;
                }
            }
            foreach ($rules as $rule) {
                if (self::isAncestor($child, $rule['path'])) {
                    $visible[$name] = VisibleChildren::PATH;

                    continue 2;
                }
            }
        }

        return new VisibleChildren($visible);
    }

    /** Whether a query that scopeVisible() restricted holds nothing back for the account: no rule, no right to see all. */
    /** @param Builder<*> $scoped */
    public static function seesNothing(Builder $scoped): bool
    {
        foreach ($scoped->getQuery()->wheres as $where) {
            if (($where['type'] ?? null) === 'raw' && ($where['sql'] ?? null) === self::NOTHING) {
                return true;
            }
        }

        return false;
    }

    /**
     * Restricts a query on `folder_index` to the folders of $share that $user
     * sees, and adds to each the columns `visibility` (`full` or `path`),
     * `rule_root` (the folder is the path of a rule that no other rule
     * covers), `sort_size` and `sort_mtime`.
     *
     * The paths of the rules go into the query as one array each, whatever
     * their number: a folder is compared with the set, never rule by rule.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function scopeVisible(Builder $query, User $user, MediaShare $share): Builder
    {
        $query->where('folder_index.media_share_id', $share->getKey())->select('folder_index.*');

        [$kind] = $this->access($user);
        if ($kind === self::ALL) {
            return $query->selectRaw("'full' as visibility, folder_index.path = '' as rule_root, folder_index.size_bytes as sort_size, folder_index.mtime as sort_mtime");
        }

        $roots = $kind === self::RULES ? self::effectiveRoots($this->rulesFor($user, $share)) : [];
        if ($roots === []) {
            return $query->whereRaw(self::NOTHING)->selectRaw("'path' as visibility, false as rule_root, 0::bigint as sort_size, ".self::EPOCH.' as sort_mtime');
        }

        [$isFull, $fullBindings] = self::inside($roots);
        // On the way to a rule: by name only. Nothing is, when a rule is on the whole share.
        $ancestors = self::ancestors($roots);
        [$isPath, $pathBindings] = $ancestors === [] ? ['false', []] : ['folder_index.path = any(?::text[])', [PathSets::textArray($ancestors)]];

        return $query
            // The size and the time a level is ordered by (and its cursors carry) are the real ones only for a
            // folder shown in full: a folder shown by name only weighs nothing and has no age to anybody.
            ->selectRaw(
                "case when {$isFull} then 'full' else 'path' end as visibility, "
                .'folder_index.path = any(?::text[]) as rule_root, '
                ."case when {$isFull} then folder_index.size_bytes else 0 end as sort_size, "
                ."case when {$isFull} then folder_index.mtime else ".self::EPOCH.' end as sort_mtime',
                [...$fullBindings, PathSets::textArray($roots), ...$fullBindings, ...$fullBindings],
            )
            ->whereRaw("({$isFull} or {$isPath})", [...$fullBindings, ...$pathBindings]);
    }

    /**
     * The condition "the folder is one of $roots or lies below one": for each depth the roots have, the first so many
     * segments of the folder's path are one of the roots of that depth. An index path has at most
     * FolderIndexEntry::MAX_DEPTH segments, which bounds the terms.
     *
     * @param  list<string>  $roots
     * @return array{literal-string, list<int|string>}
     */
    private static function inside(array $roots): array
    {
        if ($roots === ['']) {
            return ['true', []];
        }

        $byDepth = [];
        foreach ($roots as $root) {
            $byDepth[min(FolderIndexEntry::depthOf($root), FolderIndexEntry::MAX_DEPTH + 1)][] = $root;
        }
        ksort($byDepth);

        $terms = [];
        $bindings = [];
        foreach ($byDepth as $depth => $paths) {
            $terms[] = PathSets::prefix('folder_index.path').' = any(?::text[])';
            array_push($bindings, $depth, PathSets::textArray($paths));
        }

        return ['('.implode(' or ', $terms).')', $bindings];
    }

    /**
     * The folders above the roots, each once; the root of the share ('') is above every other path.
     *
     * @param  list<string>  $roots
     * @return list<string>
     */
    private static function ancestors(array $roots): array
    {
        $ancestors = [];
        foreach ($roots as $root) {
            foreach (self::above($root) as $path) {
                $ancestors[$path] = true;
            }
        }

        return array_map('strval', array_keys($ancestors));
    }

    /**
     * @return list<string> the paths above $path by segments, the root of the share first
     */
    private static function above(string $path): array
    {
        if ($path === '') {
            return [];
        }
        $above = [''];
        for ($slash = strpos($path, '/'); $slash !== false; $slash = strpos($path, '/', $slash + 1)) {
            $above[] = substr($path, 0, $slash);
        }

        return $above;
    }

    /**
     * The media shares the account sees anything of: all of them with
     * `catalog.view_all` or `grants.manage`, otherwise the ones it has a rule
     * on (its own or a default grant). The names are the account's to read,
     * the folders still go through scopeVisible().
     *
     * @return list<MediaShare>
     */
    public function visibleShares(User $user): array
    {
        [$kind] = $this->access($user);
        if (in_array($kind, [self::LOCKED, self::NONE], true)) {
            return [];
        }

        $shares = MediaShare::query()->orderByRaw('lower(name)');
        if ($kind === self::RULES) {
            $shares->whereIn('id', Grant::query()
                ->whereNull('orphaned_at')
                ->where(fn (Builder $who) => $who->whereNull('user_id')->orWhere('user_id', $user->getKey()))
                ->select('media_share_id'));
        }

        return array_values($shares->get()->all());
    }

    /**
     * May the account see the libraries of the Plex servers? Only with
     * `catalog.view_all`: a library belongs to no media share, so no rule can
     * reach it before libraries are assigned to shares (0.2.0).
     */
    public function checkLibraries(User $user): GrantDecision
    {
        [$kind, $reason] = $this->access($user);
        if ($kind === self::LOCKED) {
            return new GrantDecision(false, GrantDecision::LOCKED_USER);
        }

        return $reason === GrantDecision::VIEW_ALL
            ? new GrantDecision(true, GrantDecision::VIEW_ALL)
            : new GrantDecision(false, GrantDecision::NOT_GRANTED);
    }

    /**
     * What the account is before any rule: locked, shut out of the catalogue,
     * allowed everything (and why), or left to the rules.
     *
     * @return array{0: string, 1: 'granted'|'locked_user'|'manage'|'not_granted'|'view_all'} the case (LOCKED, NONE, ALL or RULES) and the reason it stands for
     */
    private function access(User $user): array
    {
        $credential = $user->currentAccessToken();

        $viewAll = $this->authorizer->allows($user, $credential, Permission::CatalogViewAll);
        if ($viewAll->reason === AuthorizationDecision::LOCKED) {
            return [self::LOCKED, GrantDecision::LOCKED_USER];
        }
        if ($viewAll->allowed) {
            return [self::ALL, GrantDecision::VIEW_ALL];
        }
        if ($this->authorizer->allows($user, $credential, Permission::GrantsManage)->allowed) {
            return [self::ALL, GrantDecision::MANAGE];
        }

        // Rules only count for an account that may browse the catalogue at all.
        return $this->authorizer->allows($user, $credential, Permission::CatalogBrowse)->allowed
            ? [self::RULES, GrantDecision::GRANTED]
            : [self::NONE, GrantDecision::NOT_GRANTED];
    }

    /**
     * The rules that apply to $user on $share: the account's own and the default grants.
     *
     * @return list<array{id: int, user_id: int|null, path: string}>
     */
    private function rulesFor(User $user, MediaShare $share): array
    {
        $rules = [];
        // An orphaned rule (its folder is lost to the index, see Grant) decides nothing until an operator reactivates it.
        $rows = Grant::query()
            ->where('media_share_id', $share->getKey())
            ->whereNull('orphaned_at')
            ->where(fn (Builder $who) => $who->whereNull('user_id')->orWhere('user_id', $user->getKey()))
            ->toBase()
            ->get(['id', 'user_id', 'relative_path']);
        foreach ($rows as $row) {
            $rules[] = ['id' => (int) $row->id, 'user_id' => $row->user_id === null ? null : (int) $row->user_id, 'path' => (string) $row->relative_path];
        }

        return $rules;
    }

    /**
     * The roots that say as much as all rules do: a rule inside another one adds nothing. One pass over the paths,
     * each asking the set of paths for the folders above it.
     *
     * @param  list<array{id: int, user_id: int|null, path: string}>  $rules
     * @return list<string>
     */
    private static function effectiveRoots(array $rules): array
    {
        $paths = array_fill_keys(array_column($rules, 'path'), true);
        $roots = [];
        foreach (array_keys($paths) as $path) {
            $path = (string) $path;
            foreach (self::above($path) as $above) {
                if (isset($paths[$above])) {
                    continue 2;
                }
            }
            $roots[] = $path;
        }

        return $roots;
    }

    /**
     * A user's own rule beats a default grant, and the deeper rule beats the shallower one.
     *
     * @param  array{id: int, user_id: int|null, path: string}  $a
     * @param  array{id: int, user_id: int|null, path: string}  $b
     */
    private static function moreSpecific(array $a, array $b): bool
    {
        if (($a['user_id'] === null) !== ($b['user_id'] === null)) {
            return $a['user_id'] !== null;
        }

        return strlen($a['path']) > strlen($b['path']);
    }

    /** $path is the rule path or lies below it, by segments ("Series" does not cover "Series2"). */
    private static function covers(string $rulePath, string $path): bool
    {
        return $rulePath === '' || $path === $rulePath || str_starts_with($path, $rulePath.'/');
    }

    /** $path lies on the way to $rulePath: above it, by segments. The root is above every other path. */
    private static function isAncestor(string $path, string $rulePath): bool
    {
        return $rulePath !== $path && ($path === '' ? $rulePath !== '' : str_starts_with($rulePath, $path.'/'));
    }

    private static function isClean(string $path): bool
    {
        try {
            FolderIndexEntry::assertCleanPath($path);
        } catch (InvalidIndexEntry) {
            return false;
        }

        return true;
    }
}
