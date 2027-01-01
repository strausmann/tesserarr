<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\VisibleGrants;
use App\Catalog\FriendShareSummary;
use App\Catalog\GrantGate;
use App\Catalog\GrantRules;
use App\Catalog\ShareRow;
use App\Indexing\FolderIndex;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ReferenceGate;

/*
| The grant gate and the figures of the friend's page against a plain reference (Tests\Support\ReferenceGate) on
| random trees and rule sets. GRANT_SEED repeats a run; a failure names its seed.
*/

/** Names that look alike, hold pattern characters, or mean something in SQL and in a PostgreSQL array literal. */
const HOSTILE_NAMES = [
    'Serien', 'serien', 'SERIEN', 'Serien2', 'Serien-X', 'Serien ', ' Serien', 'A', 'B', 'Ba', '1', '01', '10', '1e1',
    '%', '_', 'A%', 'A_', 'A\\', 'A\\B', '\\', '"', '"q"', "O'Neil", '{', '}', '{a,b}', 'a,b', 'NULL', 'null', '[1:2]',
    '?', '??', '$1', 'ü', 'Ü', "u\u{308}", 'ß', 'ẞ', '  ', '...', '.hidden', 'a.*', '(x)', '|', "\u{1F600}", "a\u{A0}",
];

/**
 * A tree of folders drawn from $names: few distinct names per tree, so that branches are shared.
 *
 * @param  list<string>  $names
 * @return list<string>
 */
function randomFolders(array $names): array
{
    $pool = [];
    foreach (range(1, 7) as $i) {
        $pool[] = $names[mt_rand(0, count($names) - 1)];
    }
    $folders = [];
    foreach (range(1, mt_rand(1, 30)) as $i) {
        $segments = [];
        foreach (range(1, mt_rand(1, 5)) as $level) {
            $segments[] = $pool[mt_rand(0, count($pool) - 1)];
        }
        $folders[] = implode('/', $segments);
    }

    return array_values(array_unique($folders));
}

/** @return list<array{path: string, parent: string|null, name: string, size: int, mtime: int, first_seen: int}> */
function storedFolders(MediaShare $share): array
{
    return array_values(FolderIndex::query()->where('media_share_id', $share->id)->get()->map(fn (FolderIndex $row) => [
        'path' => $row->path,
        'parent' => $row->parent_path,
        'name' => $row->name,
        'size' => $row->size_bytes,
        'mtime' => $row->mtime->getTimestamp(),
        'first_seen' => $row->first_seen_at->getTimestamp(),
    ])->all());
}

/** @return list<string> the rules that decide for $user on $share */
function activeRules(User $user, MediaShare $share): array
{
    return array_values(DB::table('grants')->where('media_share_id', $share->id)->whereNull('orphaned_at')
        ->where(fn ($who) => $who->whereNull('user_id')->orWhere('user_id', $user->id))
        ->pluck('relative_path')->all());
}

it('agrees with the reference on random trees and rule sets', function () {
    $seed = (int) (getenv('GRANT_SEED') ?: random_int(1, 2_000_000_000));
    mt_srand($seed);
    $gate = app(GrantGate::class);

    foreach (range(1, 40) as $round) {
        $why = "GRANT_SEED={$seed}, round {$round}";
        // Default grants of an earlier round would apply to this one as well.
        DB::table('grants')->delete();
        $friend = catalogFriend();
        $other = catalogFriend();
        $shares = [];
        foreach (range(1, mt_rand(1, 2)) as $number) {
            $folders = randomFolders(HOSTILE_NAMES);
            $share = indexedShare($folders, "Share {$round}-{$number} ".HOSTILE_NAMES[mt_rand(0, count(HOSTILE_NAMES) - 1)]);
            DB::table('media_shares')->where('id', $share->id)->update(['content_kind' => mt_rand(0, 1) === 0 ? 'series' : 'movies']);
            foreach (FolderIndex::query()->where('media_share_id', $share->id)->pluck('path') as $path) {
                DB::table('folder_index')->where('media_share_id', $share->id)->where('path', $path)->update([
                    'size_bytes' => mt_rand(0, 1_000_000),
                    'mtime' => gmdate('Y-m-d H:i:sP', 1_600_000_000 + mt_rand(0, 100_000_000)),
                    'first_seen_at' => gmdate('Y-m-d H:i:sP', 1_600_000_000 + mt_rand(0, 100_000_000)),
                ]);
            }
            // Gaps: a folder whose parent the index does not hold.
            if (mt_rand(0, 3) === 0) {
                DB::table('folder_index')->where('media_share_id', $share->id)->where('path', $folders[0])->delete();
            }
            $targets = [...$folders, '', 'Gone', $folders[0].'/Gone'];
            foreach ($folders as $folder) {
                $targets[] = explode('/', $folder)[0];
            }
            foreach (range(1, mt_rand(0, 8)) as $i) {
                // The whole-share rule hides everything else, so it is drawn seldom.
                $path = $targets[mt_rand(0, count($targets) - 1)];
                if ($path === '' && mt_rand(0, 3) !== 0) {
                    $path = $folders[0];
                }
                $grant = grantOn($share, [$friend, $friend, null, $other][mt_rand(0, 3)], $path);
                if (mt_rand(0, 6) === 0) {
                    $grant->forceFill(['orphaned_at' => now()])->save();
                }
            }
            $shares[] = $share;
        }
        $visited = mt_rand(0, 3) === 0 ? null : 1_600_000_000 + mt_rand(0, 100_000_000);
        if ($visited !== null) {
            foreach ($shares as $share) {
                DB::table('share_visits')->insert(['user_id' => $friend->id, 'media_share_id' => $share->id, 'last_visited_at' => gmdate('Y-m-d H:i:sP', $visited)]);
            }
        }
        asSession($friend);

        $expectedShares = [];
        foreach ($shares as $share) {
            $rules = activeRules($friend, $share);
            $folders = storedFolders($share);

            $expected = [];
            foreach ($folders as $folder) {
                $visibility = ReferenceGate::visibility($folder['path'], $rules);
                if ($visibility !== null) {
                    $full = $visibility === 'full';
                    $expected[] = [$folder['path'], $visibility, $full ? $folder['size'] : 0, $full ? $folder['mtime'] : 0];
                }
            }
            $actual = $gate->scopeVisible(FolderIndex::query(), $friend, $share)->get()->map(fn (FolderIndex $row) => [
                $row->path,
                $row->getAttribute('visibility'),
                (int) $row->getAttribute('sort_size'),
                strtotime((string) $row->getAttribute('sort_mtime')),
            ])->all();
            sort($expected);
            sort($actual);
            expect($actual)->toBe($expected, $why);

            // The state of the rules, as their keepers see it: rules of every account count.
            $all = DB::table('grants')->leftJoin('users', 'users.id', '=', 'grants.user_id')->where('media_share_id', $share->id)
                ->whereNull('orphaned_at')->get(['relative_path', 'user_id', 'username']);
            $asked = array_values(array_filter(array_column($folders, 'path'), fn (string $path) => mt_rand(0, 2) !== 0));
            $states = [];
            foreach ($asked as $path) {
                $covering = $all->filter(fn (object $rule) => ReferenceGate::visibility($path, [$rule->relative_path]) === 'full');
                $inside = $all->contains(fn (object $rule) => $rule->relative_path !== $path && ($path === '' || str_starts_with($rule->relative_path, $path.'/')));
                $names = $covering->whereNotNull('user_id')->pluck('username')->unique()->sort()->values()->all();
                $states[$path] = $covering->contains(fn (object $rule) => $rule->user_id === null)
                    ? ['state' => 'all', 'users' => []]
                    : ['state' => $names !== [] ? 'users' : ($inside ? 'partial' : 'none'), 'users' => $names];
            }
            expect(app(GrantRules::class)->statesFor($share, $asked))->toBe($states, $why);

            if ($rules !== []) {
                $default = DB::table('grants')->where('media_share_id', $share->id)->whereNull('orphaned_at')->whereNull('user_id')->exists();
                $expectedShares[$share->id] = [ReferenceGate::figures($folders, $rules, $visited), $default ? 'everyone' : 'only_you', $share->name];
            }
        }

        // The account page: the folders below each rule that applies to the account.
        foreach (app(VisibleGrants::class)->of($friend)['rules'] as $rule) {
            $below = array_filter(
                storedFolders(MediaShare::query()->findOrFail($rule['share_id'])),
                fn (array $folder) => $folder['path'] !== $rule['path'] && ($rule['path'] === '' || str_starts_with($folder['path'], $rule['path'].'/')),
            );
            expect($rule['folders'])->toBe(count($below), $why.', rule '.json_encode($rule['path']));
        }

        expect(array_map(fn (MediaShare $share) => $share->id, $gate->visibleShares($friend)))->toEqualCanonicalizing(array_keys($expectedShares), $why);

        $needle = [null, null, 'serien', 'A%', '_', '\\', '"', "'", '{', 'Ü', 'null'][mt_rand(0, 10)];
        $expected = [];
        foreach ($expectedShares as $id => [$figures, $scope, $name]) {
            $hit = $needle === null;
            foreach ($needle === null ? [] : [$name, ...$figures['names']] as $text) {
                $hit = $hit || mb_stripos($text, $needle) !== false;
            }
            if ($hit) {
                $expected[$id] = [$figures['folders'], $figures['size'], $figures['new'], $figures['changed'], $scope];
            }
        }
        $actual = [];
        foreach (app(FriendShareSummary::class)->for($friend, $needle) as $row) {
            /** @var ShareRow $row */
            $array = $row->toArray();
            $actual[$row->id] = [$row->folderCount, $row->totalSizeBytes, $row->newSinceLastVisit,
                $array['last_changed_at'] === null ? null : strtotime((string) $array['last_changed_at']), $array['scope']];
        }
        ksort($expected);
        ksort($actual);
        expect($actual)->toBe($expected, $why.', search '.json_encode($needle));

        // An account that sees everything: the same figures with one rule on the whole share.
        $viewer = asSession(userWithPermissions(['catalog.browse', 'catalog.view_all']));
        $all = collect(app(FriendShareSummary::class)->for($viewer))->keyBy(fn (ShareRow $row) => $row->id);
        foreach ($shares as $share) {
            $figures = ReferenceGate::figures(storedFolders($share), [''], null);
            $row = $all->get($share->id);
            expect([$row?->folderCount, $row?->totalSizeBytes])->toBe([$figures['folders'], $figures['size']], $why);
        }
    }
});
