<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Audit\AuditAction;
use App\MediaShares\MediaShare;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdvisoryBarrier;

/*
| Two shares for one folder at the same moment (task 22b, barrier `media-share.root-check`, after the insert and
| before the look at the root): the lock `media_shares.root` lets exactly one stay, and the one that goes is refused
| for the folder with no audit entry left behind.
*/

afterEach(function () {
    DB::table('media_shares')->delete();
});

it('lets exactly one of two simultaneous shares on one folder stay', function () {
    $root = mediaShareRoot();
    // The audit log is append-only: count what this race adds.
    $before = DB::table('audit_entries')->where('action', AuditAction::MediaShareCreated->value)->count();

    $results = AdvisoryBarrier::race(2, [
        ['point' => 'media-share.root-check', 'scenario' => 'CreateRoot', 'args' => [$root, 'Race one']],
        ['point' => 'media-share.root-check', 'scenario' => 'CreateRoot', 'args' => [$root, 'Race two']],
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true], json_encode($results))
        ->and(collect($results)->pluck('result.created')->sort()->values()->all())->toBe([false, true])
        ->and(collect($results)->pluck('result.refused')->filter()->flatten()->all())->toBe(['root_path'])
        ->and(MediaShare::query()->where('root_path', $root)->count())->toBe(1)
        ->and(DB::table('audit_entries')->where('action', AuditAction::MediaShareCreated->value)->count() - $before)->toBe(1);
});
