<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Catalog\Grant;
use App\Catalog\ShareHasGrants;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Http\Controllers\Controller;
use App\Identity\Rules\DisplayName;
use App\MediaShares\AbsolutePath;
use App\MediaShares\AllowedRoots;
use App\MediaShares\ContentKind;
use App\MediaShares\ForbiddenRoots;
use App\MediaShares\InvalidMediaShare;
use App\MediaShares\MediaShare;
use App\MediaShares\MediaShareRootRules;
use App\MediaShares\MediaShareWriter;
use App\MediaShares\Plex\FolderState;
use App\MediaShares\SiteType;
use App\Mfa\LiveSession;
use App\Models\User;
use App\Setup\ReturnPath;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The media shares page (task 17, Shares.dc.html, the part "Medienfreigaben"):
 * create a share with a name and the root folder on this server, rename it,
 * remove it. Needs `shares.manage` (route `can:`). Every change writes an
 * audit entry in the same transaction.
 *
 * - A root folder must be an absolute path that Tesserarr can read at the
 *   moment of saving (PathResolver::resolveWithin(root, '') succeeds). The
 *   refusal says only that it cannot be read, never what the file system
 *   answered.
 * - The root of a share is not changed afterwards: grants (task 20) name paths
 *   below it, and a moved root would silently give them another meaning. To
 *   point at another folder, make a new share.
 * - Only the central site type is offered in 0.1.0: a satellite share needs a
 *   satellite to belong to, which arrives with task 18. The model already
 *   holds both shapes.
 * - The page props list the fields the page shows and nothing else: the path
 *   mappings of a share (Spec 16.17 e) are never among them, and no request
 *   field sets them.
 */
final class MediaShareController extends Controller
{
    private const NAME_MAX = 80;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly MediaShareRootRules $rules,
        private readonly ForbiddenRoots $forbidden,
        private readonly AllowedRoots $allowed,
        private readonly MediaShareWriter $writer,
    ) {}

    public function index(): Response
    {
        return Inertia::render('admin/MediaShares', [
            'shares' => MediaShare::query()->orderByRaw('lower(name)')->get()->map(fn (MediaShare $share) => [
                'id' => $share->id,
                'name' => $share->name,
                'site_type' => $share->site_type->value,
                'content_kind' => $share->content_kind->value,
                'root_path' => $share->root_path,
                'root_name' => $share->root_name,
                'readable' => $share->site_type === SiteType::Central && $this->readable((string) $share->root_path),
                // A share that was made before its folder was forbidden stays; the list says so (task 22b).
                'forbidden' => $share->site_type === SiteType::Central && $this->forbiddenNow((string) $share->root_path),
            ])->all(),
        ]);
    }

    /**
     * The page for a new share (task 22b): "From Plex" when a Plex connection exists, otherwise
     * "By hand". `return` is a way back (the guided setup) and only a relative path is kept.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('admin/MediaShareNew', [
            'connections' => Connection::query()->where('kind', ConnectionKind::Plex->value)->orderByRaw('lower(name)')->get()
                ->map(fn (Connection $connection) => ['id' => $connection->id, 'slug' => $connection->slug, 'name' => $connection->name])->all(),
            'return' => ReturnPath::parse($request->query('return')),
            'roots_limited' => $this->allowed->configured(),
            // For the note under the folder field while it is typed; the list of the shares shows the same.
            'shares' => MediaShare::query()->where('site_type', SiteType::Central->value)->orderByRaw('lower(name)')->get()
                ->map(fn (MediaShare $share) => ['name' => $share->name, 'root_path' => $share->root_path])->all(),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $actor): RedirectResponse
    {
        $valid = $request->validate([
            'name' => $this->nameRules(null),
            'site_type' => ['required', 'string', 'in:'.SiteType::Central->value],
            'root_path' => ['required', 'string', $this->readableRoot()],
            'content_kind' => $this->contentKindRules(),
            'return' => ['sometimes', 'nullable', 'string'],
        ]);

        // The folder itself, not a path that leads to it: a root given through a symlink must
        // not move the share when the link is retargeted later (the root never changes).
        $root = (string) $this->rules->resolve(AbsolutePath::clean($valid['root_path']));
        // A folder in or above another share is allowed, and said (by real path, so through a link too).
        $overlapping = $this->rules->relate($this->rules->index(), $root)['overlapping'];

        try {
            $share = $this->writer->createCentral(Actor::user($actor), (string) $valid['name'], $root, (string) ($valid['content_kind'] ?? ContentKind::Other->value));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('media_shares.name.taken')]);
        }

        Inertia::flash('toast', $overlapping === null
            ? ['type' => 'success', 'message' => __('media_shares.created', ['name' => $share->name])]
            : ['type' => 'warning', 'message' => __('media_shares.created_overlapping', ['name' => $share->name, 'other' => $overlapping->name])]);

        // Back to the guided setup when it opened this page (a path of this application only), as the import does.
        $back = ReturnPath::parse($valid['return'] ?? null);

        return $back !== null ? redirect($back) : to_route('media-shares.index');
    }

    public function update(Request $request, int $share, #[CurrentUser] User $actor): RedirectResponse
    {
        $model = MediaShare::query()->findOrFail($share);
        $valid = $request->validate(['name' => $this->nameRules($model), 'content_kind' => $this->contentKindRules()]);
        $previous = $model->name;

        try {
            DB::transaction(function () use ($model, $valid, $previous, $actor): void {
                LiveSession::lockActor();
                $model->update(['name' => (string) $valid['name'], 'content_kind' => (string) ($valid['content_kind'] ?? $model->content_kind->value)]);
                $this->audit->record(AuditAction::MediaShareChanged, Actor::user($actor), $model, ['share' => $model->name, 'previous' => $previous]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('media_shares.name.taken')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('media_shares.saved')]);

        return to_route('media-shares.index');
    }

    public function destroy(int $share, #[CurrentUser] User $actor): RedirectResponse
    {
        $model = MediaShare::query()->findOrFail($share);

        // A share with grant rules is not removed (#224): its rules would go with it unseen. The foreign key
        // (restrict) is the second line for a rule that is written between this check and the delete.
        try {
            DB::transaction(function () use ($model, $actor): void {
                LiveSession::lockActor();
                if (Grant::query()->where('media_share_id', $model->id)->exists()) {
                    throw new ShareHasGrants;
                }
                $model->delete();
                $this->audit->record(AuditAction::MediaShareDeleted, Actor::user($actor), $model, ['share' => $model->name]);
            }, 3);
        } catch (ShareHasGrants) {
            throw ValidationException::withMessages(['share' => __('media_shares.has_grants')]);
        } catch (QueryException $failure) {
            // 23503: foreign_key_violation, a rule written after the check above.
            if ($failure->getCode() !== '23503') {
                throw $failure;
            }
            throw ValidationException::withMessages(['share' => __('media_shares.has_grants')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('media_shares.deleted', ['name' => $model->name])]);

        return to_route('media-shares.index');
    }

    /** @return list<mixed> what the share holds, for the row of the friend's list (task 21a); left out, it stays */
    private function contentKindRules(): array
    {
        return ['sometimes', 'string', Rule::in(ContentKind::values())];
    }

    /** @return list<mixed> */
    private function nameRules(?MediaShare $own): array
    {
        return [
            'required', 'string', 'min:1', 'max:'.self::NAME_MAX, new DisplayName,
            function (string $attribute, mixed $value, Closure $fail) use ($own): void {
                $taken = MediaShare::query()->whereRaw('lower(name) = ?', [mb_strtolower((string) $value)])
                    ->when($own !== null, fn ($q) => $q->whereKeyNot($own?->getKey()))->exists();
                if ($taken) {
                    $fail('media_shares.name.taken')->translate();
                }
            },
        ];
    }

    /**
     * An absolute path to a folder Tesserarr can read now. The share stores
     * the clean form of the text (no trailing or doubled slash, the model does
     * that); the refusal is about the typed text, and its message does not
     * repeat it.
     */
    private function readableRoot(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                $clean = AbsolutePath::clean($value);
            } catch (InvalidMediaShare) {
                $fail('media_shares.root.format')->translate();

                return;
            }
            $real = $this->rules->resolve($clean);
            $refusal = $this->rules->refusal($clean, $real);
            if ($refusal === FolderState::ForbiddenRoot) {
                $fail('media_shares.root.forbidden')->translate();

                return;
            }
            if ($real === null) {
                $fail('media_shares.root.unreadable')->translate();

                return;
            }
            if ($refusal === FolderState::OutsideAllowedRoots) {
                $fail('media_shares.root.outside_allowed')->translate();

                return;
            }
            // One folder, one share is decided in one place only: MediaShareWriter, under the lock.
        };
    }

    /** Is the folder of a share on a forbidden path today? Text and, where it can be read, the real path count. */
    private function forbiddenNow(string $root): bool
    {
        $real = $this->rules->resolve($root);

        return $this->forbidden->forbids($root) || ($real !== null && $this->forbidden->forbids($real));
    }

    private function readable(string $root): bool
    {
        return $this->rules->resolve($root) !== null;
    }
}
