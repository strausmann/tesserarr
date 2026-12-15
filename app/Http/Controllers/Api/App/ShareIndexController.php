<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Catalog\Attributes\CatalogAccess;
use App\Http\Controllers\Controller;
use App\Indexing\FolderIndex;
use App\Indexing\FolderIndexEntry;
use App\Indexing\IndexRunner;
use App\Indexing\InvalidIndexEntry;
use App\Indexing\RescanFolder;
use App\Indexing\ScanMode;
use App\MediaShares\MediaShare;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Ordner neu einlesen" of the level browser (task 21, grants.manage): queues
 * a full read of one folder of the index and everything below it (RescanFolder,
 * the same entry as `tesserarr:index:rebuild --path=`) and answers at once
 * with 202. The path is one the page took from the index, never free text: it
 * must be clean, and the index must know it; both are checked here, before
 * anything is queued, and again in the job. A rescan that is queued or running
 * already, or a scan of the share by anything else, is answered 409 `scan_running`.
 */
final class ShareIndexController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly Dispatcher $bus) {}

    #[CatalogAccess(reads: false)]
    public function rescan(Request $request, int $share, #[CurrentUser] User $user): JsonResponse
    {
        $valid = $request->validate(['path' => ['present', 'nullable', 'string', 'max:2048']]);
        $model = MediaShare::query()->findOrFail($share);
        $path = is_string($valid['path'] ?? null) ? $valid['path'] : '';

        try {
            FolderIndexEntry::assertCleanPath($path);
        } catch (InvalidIndexEntry) {
            return response()->json(['error' => 'invalid_path'], 422);
        }
        if ($path !== '' && ! FolderIndex::query()->where('media_share_id', $model->id)->where('path', $path)->exists()) {
            return response()->json(['error' => 'unknown_path'], 422);
        }

        if (IndexRunner::isScanning($model)) {
            return response()->json(['error' => 'scan_running'], 409);
        }
        $lock = Cache::lock(RescanFolder::lockKey($model->id), RescanFolder::LOCK_SECONDS);
        if (! $lock->get()) {
            return response()->json(['error' => 'scan_running'], 409);
        }

        try {
            $this->bus->dispatch(new RescanFolder($model->id, $path, $lock->owner()));
        } catch (Throwable $notQueued) {
            // Nothing will ever give this lock back: do not keep the share shut for two hours.
            $lock->release();

            throw $notQueued;
        }
        $this->audit->record(AuditAction::MediaShareReindexed, Actor::user($user), $model, ['share' => $model->name, 'mode' => ScanMode::Full->value, 'subtree' => $path !== '']);

        return response()->json(['queued' => true, 'path' => $path], 202);
    }
}
