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
 *    run on that query as a CTE. A folder the account sees by name only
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

        $sql = 'with v as ('.$scoped->toSql().'), '
            ."r as (select a.path, a.sort_size from v a where a.visibility = 'full' "
            ."and not exists (select 1 from v p where p.path = a.parent_path and p.visibility = 'full')) "
            .'select (select coalesce(sum(sort_size), 0) from r) as total_size, '
            ."(select max(sort_mtime) from v where visibility = 'full') as last_changed, "
            .'count(c.path) as folder_count, '
            .'count(c.path) filter (where c.first_seen_at > ?::timestamptz) as new_count, '
            ."coalesce(bool_or(c.name ilike ? escape '\\'), false) as name_hit "
            ."from v c where c.visibility = 'full' and c.parent_path in (select path from r)";

        $row = DB::selectOne($sql, [
            ...$scoped->getBindings(),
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
        $rules = Grant::query()
            ->whereIn('media_share_id', $shareIds)
            ->whereNull('orphaned_at')
            ->where(fn ($who) => $who->whereNull('user_id')->orWhere('user_id', $user->getKey()))
            ->get(['media_share_id', 'user_id']);

        $audiences = [];
        foreach ($rules->groupBy('media_share_id') as $shareId => $group) {
            $audiences[(int) $shareId] = $group->contains(fn (Grant $rule) => $rule->user_id === null) ? 'everyone' : 'only_you';
        }

        return $audiences;
    }

    private static function needle(?string $search): ?string
    {
        $needle = trim((string) $search);

        return $needle === '' ? null : mb_substr($needle, 0, 80);
    }
}
