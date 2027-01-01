<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Catalog\Attributes\CatalogAccess;
use App\Catalog\BulkGrantAction;
use App\Catalog\Grant;
use App\Catalog\GrantChange;
use App\Catalog\GrantRules;
use App\Catalog\InvalidBulkAction;
use App\Http\Controllers\Controller;
use App\Indexing\FolderIndex;
use App\MediaShares\MediaShare;
use App\Mfa\LiveSession;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The rules of a media share for the people who keep them (task 21,
 * grants.manage): the list, the bulk action of the level browser (grant or
 * revoke on up to BulkGrantAction::MAX_PATHS folders, all or nothing) and
 * the removal of one rule. None of these shows a folder; the permission on
 * the route is the guard (#[CatalogAccess(reads: false)]).
 */
final class GrantController extends Controller
{
    public function __construct(
        private readonly GrantRules $rules,
        private readonly BulkGrantAction $bulk,
        private readonly AuditLogger $audit,
        private readonly DatabaseManager $db,
    ) {}

    #[CatalogAccess(reads: false)]
    public function index(Request $request, int $share): JsonResponse
    {
        // "" is a path (the whole share), so the cursor is there when its id is.
        $valid = $request->validate(['after_path' => ['nullable', 'string', 'max:2048', 'not_regex:/\x00/'], 'after_id' => ['nullable', 'integer', 'min:0']]);
        $model = MediaShare::query()->findOrFail($share);
        $after = isset($valid['after_id']) ? [(string) ($valid['after_path'] ?? ''), (int) $valid['after_id']] : null;

        return response()->json($this->rules->page($model, $after));
    }

    #[CatalogAccess(reads: false)]
    public function bulk(Request $request, int $share, #[CurrentUser] User $user): JsonResponse
    {
        // Counted before the rules: `paths.*` expands to one rule per entry, which takes seconds for a body full of them.
        $paths = $request->input('paths');
        if (is_array($paths) && count($paths) > BulkGrantAction::MAX_PATHS) {
            return response()->json(['error' => InvalidBulkAction::TOO_MANY], 422);
        }

        $valid = $request->validate([
            'paths' => ['required', 'array', 'max:'.BulkGrantAction::MAX_PATHS],
            'paths.*' => ['present', 'nullable', 'string', 'max:2048'],
            'action' => ['required', 'in:grant,revoke'],
            'audience' => ['required', 'in:all,user'],
            'user_id' => ['required_if:audience,user', 'nullable', 'integer', 'min:1'],
        ]);
        $model = MediaShare::query()->findOrFail($share);
        $userId = $valid['audience'] === 'user' ? (int) $valid['user_id'] : null;
        $change = $valid['action'] === 'grant'
            ? ($userId === null ? GrantChange::grantDefault() : GrantChange::grantUser($userId))
            : GrantChange::revoke($userId);

        try {
            $result = $this->bulk->apply(Actor::user($user), $user, $model, array_map(fn ($p) => (string) $p, array_values($valid['paths'])), $change);
        } catch (InvalidBulkAction $refused) {
            return response()->json(['error' => $refused->reason], 422);
        }

        return response()->json($result->toArray());
    }

    /**
     * Takes up a rule whose folder the index lost (Grant::$orphaned_at) again. Only when the index knows the folder
     * now, and the operator, not a scan, says it is the same folder.
     */
    #[CatalogAccess(reads: false)]
    public function reactivate(int $grant, #[CurrentUser] User $user): JsonResponse
    {
        $rule = Grant::query()->with('share', 'user:id,username')->findOrFail($grant);
        if ($rule->orphaned_at === null) {
            return response()->json(['error' => 'not_orphaned'], 422);
        }

        $refused = null;
        $this->db->transaction(function () use ($rule, $user, &$refused): void {
            LiveSession::lockAccount($user);
            // The folder row is locked until the commit: a scan that would remove the folder waits, so that the
            // rule cannot come back to life on a folder that is gone a moment later (and be inherited by a new one).
            $known = $rule->relative_path === '' || FolderIndex::query()->where('media_share_id', $rule->media_share_id)
                ->where('path', $rule->relative_path)->lockForUpdate()->exists();
            if (! $known) {
                $refused = 'unknown_path';

                return;
            }
            $rule->forceFill(['orphaned_at' => null])->save();
            $this->audit->record(AuditAction::GrantReactivated, Actor::user($user), $rule->share, [
                'share' => $rule->share?->name, 'count' => 1, 'changed' => 1, 'audience' => $rule->user_id === null ? 'all' : 'user',
                'user' => $rule->user_id, 'path' => $rule->relative_path,
            ]);
        }, 3);

        if ($refused !== null) {
            return response()->json(['error' => $refused], 422);
        }

        return response()->json(['reactivated' => true]);
    }

    #[CatalogAccess(reads: false)]
    public function destroy(int $grant, #[CurrentUser] User $user): JsonResponse
    {
        $rule = Grant::query()->with('share', 'user:id,username')->findOrFail($grant);

        $stillVisible = [];
        $this->db->transaction(function () use ($rule, $user, &$stillVisible): void {
            LiveSession::lockAccount($user);
            $rule->delete();
            $stillVisible = $rule->share === null ? [] : $this->rules->coveredAfterRevoke($rule->share, [$rule->relative_path], $rule->user_id);
            $this->audit->record(AuditAction::GrantDeleted, Actor::user($user), $rule->share, [
                'share' => $rule->share?->name, 'count' => 1, 'changed' => 1, 'audience' => $rule->user_id === null ? 'all' : 'user',
                'user' => $rule->user_id, 'path' => $rule->relative_path,
            ]);
        }, 3);

        return response()->json(['removed' => true, 'still_visible' => $stillVisible]);
    }
}
