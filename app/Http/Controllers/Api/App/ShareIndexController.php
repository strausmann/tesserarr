<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Catalog\Attributes\CatalogAccess;
use App\Execution\PathOutsideShare;
use App\Http\Controllers\Controller;
use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\Indexing\IndexRunner;
use App\Indexing\IndexScanFailed;
use App\Indexing\InvalidIndexEntry;
use App\Indexing\ScanAlreadyRunning;
use App\Indexing\ScanMode;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Ordner neu einlesen" of the level browser (task 21, grants.manage): reads
 * one folder of the index and everything below it again, in full, through the
 * same entry as `tesserarr:index:rebuild --path=` (IndexRunner). The path is
 * one the page took from the index, never free text: it must be clean, and
 * the index must know it. A scan that runs already is told as such.
 */
final class ShareIndexController extends Controller
{
    public function __construct(private readonly IndexRunner $runner, private readonly AuditLogger $audit) {}

    #[CatalogAccess(reads: false)]
    public function rescan(Request $request, int $share, #[CurrentUser] User $user): JsonResponse
    {
        $valid = $request->validate(['path' => ['present', 'nullable', 'string', 'max:2048']]);
        $model = MediaShare::query()->findOrFail($share);
        $path = is_string($valid['path'] ?? null) ? $valid['path'] : '';

        try {
            $known = $path === '' || FolderIndex::query()->where('media_share_id', $model->id)->where('path', $path)->exists();
            // The path is checked as a clean one before the index is asked: a path that is not clean is no folder at all.
            FolderIndexEntry::assertCleanPath($path);
            if (! $known) {
                return response()->json(['error' => 'unknown_path'], 422);
            }
            $delta = $this->runner->run($model, ScanMode::Full, $path);
        } catch (InvalidIndexEntry) {
            return response()->json(['error' => 'invalid_path'], 422);
        } catch (ScanAlreadyRunning) {
            return response()->json(['error' => 'scan_running'], 409);
        } catch (PathOutsideShare) {
            return response()->json(['error' => 'path_outside_share'], 422);
        } catch (IndexScanFailed $failed) {
            return response()->json(['error' => 'scan_failed', 'reason' => $failed->reason], 502);
        }

        $this->audit->record(AuditAction::MediaShareReindexed, Actor::user($user), $model, ['share' => $model->name, 'mode' => ScanMode::Full->value, 'subtree' => $path !== '']);

        return response()->json(['rescanned' => $path, 'folders' => $delta->upserted, 'removed' => $delta->removed]);
    }
}
