<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Concurrency\ConcurrencyBarrier;
use App\Concurrency\InvariantGuard;
use App\MediaShares\Plex\FolderState;
use App\Mfa\LiveSession;
use Illuminate\Validation\ValidationException;

/**
 * Writes a central media share made by hand (task 22b): the share and its audit entry first, then the lock
 * `media_shares.root`, then one more look at the root. The import from Plex works in the same order, so a form and
 * an import (or two forms) that name one folder at the same moment end with one share: the one that comes second
 * finds the first and is refused.
 */
final class MediaShareWriter
{
    public function __construct(
        private readonly InvariantGuard $invariants,
        private readonly ConcurrencyBarrier $barrier,
        private readonly AuditLogger $audit,
        private readonly MediaShareRootRules $rules,
    ) {}

    /**
     * @param  string  $realRoot  the real path of the folder (MediaShareRootRules::resolve)
     *
     * @throws ValidationException when another share has this root by now
     */
    public function createCentral(Actor $actor, string $name, string $realRoot, string $kind): MediaShare
    {
        // The value that is written is held against the closed and allowed folders here, whatever an earlier check said.
        $refusal = $this->rules->refusal($realRoot, $realRoot);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['root_path' => __($refusal === FolderState::OutsideAllowedRoots ? 'media_shares.root.outside_allowed' : 'media_shares.root.forbidden')]);
        }

        /** @var MediaShare $share */
        $share = $this->invariants->underLock(
            'media_shares.root',
            function () use ($actor, $name, $realRoot, $kind): MediaShare {
                LiveSession::lockActor();
                $share = MediaShare::query()->create([
                    'name' => $name,
                    'site_type' => SiteType::Central,
                    'root_path' => $realRoot,
                    'content_kind' => $kind,
                ]);
                $this->audit->record(AuditAction::MediaShareCreated, $actor, $share, ['share' => $share->name, 'site' => $share->site_type->value]);
                $this->barrier->reached('media-share.root-check');

                return $share;
            },
            fn (MediaShare $share): bool => ! MediaShareRootRules::sameRootInDatabase($realRoot, (int) $share->getKey()),
            ValidationException::withMessages(['root_path' => __('media_shares.root.duplicate')]),
        );

        return $share;
    }
}
