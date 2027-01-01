<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Accounts\VisibleGrants;
use App\Catalog\FriendShareSummary;
use App\Catalog\GrantGate;
use App\Catalog\GrantRules;
use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\ReferenceGate;

/*
| Fixed shapes that the random trees of GrantGateReferenceTest seldom or never draw: rules and folders as deep as the
| index goes and rules deeper than that, and names that begin like a neighbour's.
*/

/** Fails unless the gate, the figures and the folder count of the account page agree with the reference. */
function expectTheReference(User $friend, MediaShare $share, string $rule): void
{
    $why = 'rule '.$rule;
    $folders = array_values(FolderIndex::query()->where('media_share_id', $share->id)->get()->map(fn (FolderIndex $row) => [
        'path' => $row->path, 'parent' => $row->parent_path, 'name' => $row->name, 'size' => $row->size_bytes,
        'mtime' => $row->mtime->getTimestamp(), 'first_seen' => $row->first_seen_at->getTimestamp(),
    ])->all());

    $expected = [];
    foreach ($folders as $folder) {
        $visibility = ReferenceGate::visibility($folder['path'], [$rule]);
        if ($visibility !== null) {
            $expected[$folder['path']] = $visibility;
        }
    }
    $actual = app(GrantGate::class)->scopeVisible(FolderIndex::query(), $friend, $share)->get()
        ->mapWithKeys(fn (FolderIndex $row) => [$row->path => $row->getAttribute('visibility')])->all();
    ksort($expected);
    ksort($actual);
    expect($actual)->toBe($expected, $why);

    $figures = ReferenceGate::figures($folders, [$rule], null);
    [$summary] = app(FriendShareSummary::class)->for($friend);
    expect([$summary->folderCount, $summary->totalSizeBytes])->toBe([$figures['folders'], $figures['size']], $why);

    $below = array_filter($folders, fn (array $folder) => $folder['path'] !== $rule && str_starts_with($folder['path'], $rule.'/'));
    [$listed] = app(VisibleGrants::class)->of($friend)['rules'];
    expect($listed['folders'])->toBe(count($below), $why);

    $states = app(GrantRules::class)->statesFor($share, array_column($folders, 'path'));
    foreach ($folders as $folder) {
        if ($folder['path'] === '') {
            continue;
        }
        $covered = ReferenceGate::visibility($folder['path'], [$rule]) === 'full';
        $state = $covered ? 'users' : (str_starts_with($rule, $folder['path'].'/') ? 'partial' : 'none');
        expect($states[$folder['path']]['state'])->toBe($state, $why.', folder '.$folder['path']);
    }
}

it('agrees with the reference at every depth the index has, and for rules deeper than that', function (int $depth) {
    $friend = asSession(catalogFriend());
    $chain = array_map(fn (int $level) => 'd'.$level, range(1, FolderIndexEntry::MAX_DEPTH));
    // A side branch next to the chain on several levels, so that there is something the rule does not cover.
    $folders = [implode('/', $chain)];
    foreach ([0, 5, 30, FolderIndexEntry::MAX_DEPTH - 1] as $level) {
        $folders[] = implode('/', [...array_slice($chain, 0, $level), 'side']);
    }
    $share = indexedShare($folders);
    $rule = implode('/', array_map(fn (int $level) => 'd'.$level, range(1, $depth)));
    // Written past the model, which refuses a path the index cannot hold.
    DB::table('grants')->insert([
        'media_share_id' => $share->id, 'user_id' => $friend->id, 'relative_path' => $rule, 'created_at' => now(), 'updated_at' => now(),
    ]);

    expectTheReference($friend, $share, $rule);
})->with([1, 5, 6, 7, 12, 33, FolderIndexEntry::MAX_DEPTH - 1, FolderIndexEntry::MAX_DEPTH, FolderIndexEntry::MAX_DEPTH + 1, FolderIndexEntry::MAX_DEPTH + 6]);

it('takes a rule for its folder and not for a neighbour whose name begins the same', function (string $rule) {
    $friend = asSession(catalogFriend());
    $names = ['Serien', 'Serien2', 'A', 'A B', 'A!', 'A.', 'A0'];
    $share = indexedShare([
        ...array_map(fn (string $name) => $name.'/inside', $names),
        ...array_map(fn (string $name) => 'top/'.$name.'/inside', $names),
    ]);
    grantOn($share, $friend, $rule);

    expectTheReference($friend, $share, $rule);
})->with(['Serien', 'Serien2', 'A', 'A B', 'A!', 'top/Serien', 'top/A', 'top/A B', 'top/A!']);
