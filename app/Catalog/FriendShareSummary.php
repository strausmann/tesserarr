<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use App\Indexing\FolderIndex;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The friend's list of shares with key figures (task 21a, Friend-Home.dc.html
 * "Deine Freigaben"). A figure tells something about folders, so none of it is
 * counted anywhere but on what the grant gate shows the account:
 *
 *  - which shares: GrantGate::visibleShares(), once;
 *  - which folders: GrantGate::scopeVisible(), once per share, and the sums
 *    run on that query as a CTE (its column `rule_root` marks the rule folders). A folder the account sees by name only
 *    (`path`) is not a granted folder: it is not counted and weighs nothing.
 *    The class reads no folder any other way.
 *
 * The shared level of a share is made of its roots: the full folders whose
 * parent the account does not see in full (a rule's folder, or the share root
 * for a rule on the whole share). Nested rules therefore add no root. Of the
 * roots, `totalSizeBytes` is the sum of their sizes, `folderCount` the number
 * of folders directly inside them, `newSinceLastVisit` the part of those first
 * seen after the last visit; `lastChangedAt` is the newest time of any full
 * folder.
 *
 * The scope of a row (everyone or only you) reads the rules of the account
 * itself, once for all shares: the rule, not a folder, so no figure of a folder
 * leaves that way.
 */
final class FriendShareSummary
{
    public function __construct(private readonly GrantGate $gate) {}

    /**
     * The rows of the shares the account sees, by share name.
     *
     * @param  string|null  $search  keeps the shares whose name or whose shared top level folders contain this text
     * @return list<ShareRow>
     */
    public function for(User $user, ?string $search = null): array
    {
        $needle = self::needle($search);
        $shares = $this->gate->visibleShares($user);
        if ($shares === []) {
            return [];
        }

        // The connection of every share in one query (task 22c), for the link "Open in Plex"; the identifier of the
        // server is read from here and never leaves as anything but part of that link.
        (new EloquentCollection($shares))->load(['plexConnection' => fn ($query) => $query->select(['id', 'kind', 'machine_identifier'])]);

        $audiences = $this->audiences($user, array_map(fn (MediaShare $share) => $share->id, $shares));
        $visits = ShareVisit::query()->where('user_id', $user->getKey())->pluck('last_visited_at', 'media_share_id');

        $rows = [];
        foreach ($shares as $share) {
            $visited = $visits[$share->id] ?? null;
            $figures = $this->figures($user, $share, $visited instanceof Carbon ? $visited : ($visited === null ? null : Carbon::parse($visited)), $needle);
            $row = new ShareRow(
                $share->id,
                $share->name,
                $share->content_kind,
                $figures['folders'],
                $figures['size'],
                $audiences[$share->id] ?? 'everyone',
                $figures['new'],
                $figures['changed'],
                $needle !== null && mb_stripos($share->name, $needle) !== false || $figures['hit'],
                $share->plexOpenUrl(),
            );
            if ($needle === null || $row->nameMatches) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * The sums over rows, as the summary line shows them.
     *
     * @param  list<ShareRow>  $rows
     * @return array{folder_count: int, total_size_bytes: int, new_since_last_visit: int}
     */
    public static function totals(array $rows): array
    {
        return [
            'folder_count' => array_sum(array_map(fn (ShareRow $row) => $row->folderCount, $rows)),
            'total_size_bytes' => array_sum(array_map(fn (ShareRow $row) => $row->totalSizeBytes, $rows)),
            'new_since_last_visit' => array_sum(array_map(fn (ShareRow $row) => $row->newSinceLastVisit, $rows)),
        ];
    }

    /**
     * Notes that the account has opened the list now: the baseline of the next
     * "new since your last visit". Called after the figures are made, never by
     * a tool reading the same figures.
     *
     * @param  list<ShareRow>  $rows
     */
    public function markVisited(User $user, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $now = now();
        DB::table('share_visits')->upsert(
            array_map(fn (ShareRow $row) => ['user_id' => $user->getKey(), 'media_share_id' => $row->id, 'last_visited_at' => $now], $rows),
            ['user_id', 'media_share_id'],
            ['last_visited_at'],
        );
    }

    /**
     * @return array{folders: int, size: int, new: int, changed: Carbon|null, hit: bool}
     */
    private function figures(User $user, MediaShare $share, ?Carbon $visited, ?string $needle): array
    {
        $scoped = $this->gate->scopeVisible(FolderIndex::query(), $user, $share);
        if (GrantGate::seesNothing($scoped)) {
            return ['folders' => 0, 'size' => 0, 'new' => 0, 'changed' => null, 'hit' => false];
        }

        // A root of the shared level: a full folder that is the path of a rule, or whose parent the index does not
        // hold (any other full folder lies inside a full one). The folders inside the roots are counted by one
        // grouping of both, so the work grows with the folders, not with folders times roots.
        $sql = 'with v as ('.$scoped->toSql().'), '
            ."f as (select path, parent_path, name, sort_size, sort_mtime, first_seen_at, rule_root from v where visibility = 'full'), "
            .'r as (select a.path, a.sort_size from f a where a.rule_root or (a.parent_path is not null and not exists '
            .'(select 1 from folder_index p where p.media_share_id = ? and p.path = a.parent_path))), '
            .'g as (select count(*) filter (where not u.is_root) as folder_count, '
            .'count(*) filter (where not u.is_root and u.first_seen_at > ?::timestamptz) as new_count, '
            ."bool_or(u.name ilike ? escape '\\') filter (where not u.is_root) as name_hit "
            .'from (select path as folder, true as is_root, null::text as name, null::timestamptz as first_seen_at from r '
            .'union all select parent_path, false, name, first_seen_at from f where parent_path is not null) u '
            .'group by u.folder having bool_or(u.is_root)) '
            .'select (select coalesce(sum(sort_size), 0) from r) as total_size, '
            .'(select max(sort_mtime) from f) as last_changed, '
            .'coalesce(sum(folder_count), 0) as folder_count, '
            .'coalesce(sum(new_count), 0) as new_count, '
            .'coalesce(bool_or(name_hit), false) as name_hit '
            .'from g';

        $row = DB::selectOne($sql, [
            ...$scoped->getBindings(),
            $share->getKey(),
            $visited?->utc()->format('Y-m-d H:i:s.uP'),
            $needle === null ? null : '%'.addcslashes($needle, '\\%_').'%',
        ]);

        return [
            'folders' => (int) $row->folder_count,
            'size' => (int) $row->total_size,
            'new' => (int) $row->new_count,
            'changed' => $row->last_changed === null ? null : Carbon::parse($row->last_changed),
            'hit' => (bool) $row->name_hit,
        ];
    }

    /**
     * Per share: `everyone` when a default grant is active on it (or the account has no rule at all, as an
     * account that sees everything), `only_you` when only the account's own rules are.
     *
     * @param  list<int>  $shareIds
     * @return array<int, 'everyone'|'only_you'>
     */
    private function audiences(User $user, array $shareIds): array
    {
        $rows = Grant::query()
            ->whereIn('media_share_id', $shareIds)
            ->whereNull('orphaned_at')
            ->where(fn ($who) => $who->whereNull('user_id')->orWhere('user_id', $user->getKey()))
            ->groupBy('media_share_id')
            ->selectRaw('media_share_id, bool_or(user_id is null) as for_everyone')
            ->toBase()
            ->get();

        $audiences = [];
        foreach ($rows as $row) {
            $audiences[(int) $row->media_share_id] = $row->for_everyone ? 'everyone' : 'only_you';
        }

        return $audiences;
    }

    private static function needle(?string $search): ?string
    {
        $needle = trim((string) $search);

        return $needle === '' ? null : mb_substr($needle, 0, 80);
    }
}
