<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Concurrency\ConcurrencyBarrier;
use App\Concurrency\InvariantGuard;
use App\Connections\Connection;
use App\Connections\Plex\PlexUnavailable;
use App\MediaShares\AbsolutePath;
use App\MediaShares\InvalidMediaShare;
use App\MediaShares\MediaShare;
use App\MediaShares\MediaShareRootRules;
use App\MediaShares\SiteType;
use App\Mfa\LiveSession;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Makes media shares from the ticked rows of a Plex library (task 22b): all of them or none,
 * one audit entry each, in one transaction. The server checks every row again (what the page
 * showed counts for nothing): the real path and the forbidden and allowed roots outside the lock,
 * because a network file system is slow; inside the lock `media_shares.root` only database
 * comparisons are made (a root that exists already, the number of remembered pairs).
 *
 * The share keeps its origin (`plex_connection_id`, `plex_section_key`), set here by `forceFill`
 * and nowhere else: no request field and no `#[Fillable]` entry reaches it. `path_mappings` is not touched,
 * and `root_path` is the real path (as in the form made by hand), not the text that was typed.
 */
final class PlexShareImporter
{
    /** Rows one call creates. */
    public const MAX_ROWS = 50;

    public function __construct(
        private readonly ShareProposals $proposals,
        private readonly MediaShareRootRules $rules,
        private readonly PlexPathTranslator $translator,
        private readonly InvariantGuard $invariants,
        private readonly ConcurrencyBarrier $barrier,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<ImportRow>  $rows
     * @return list<MediaShare>
     *
     * @throws ImportRejected nothing was created; `rows` names what is wrong per row
     */
    public function import(Actor $actor, Connection $connection, array $rows, bool $remember): array
    {
        if ($rows === []) {
            throw new ImportRejected([], 'empty');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new ImportRejected([], 'too_many');
        }

        $plan = $this->plan($connection, $rows);

        $violation = new ImportRejected;
        try {
            /** @var list<MediaShare> $created */
            $created = $this->invariants->underLock(
                'media_shares.root',
                fn (): array => $this->create($actor, $connection, $rows, $plan, $remember),
                fn (array $shares): bool => $this->holds($connection, $shares, $plan, $violation),
                $violation,
            );
        } catch (UniqueConstraintViolationException) {
            // A name was taken between the check and the insert (the unique index `media_shares_name_lower_unique`).
            throw new ImportRejected($this->nameConflicts($rows));
        }

        return $created;
    }

    /**
     * Every row against the rules, outside the lock.
     *
     * @param  list<ImportRow>  $rows
     * @return list<array{real: string, clean: string}>
     */
    private function plan(Connection $connection, array $rows): array
    {
        // The origin a row records (`plex_section_key`) is a library the server lists now, not a free text.
        try {
            $known = $this->proposals->libraryKeys($connection);
        } catch (PlexUnavailable) {
            throw new ImportRejected([], 'plex_unavailable');
        }
        foreach ($rows as $row) {
            if (! in_array($row->sectionKey, $known, true)) {
                throw new ImportRejected([], 'unknown_library');
            }
        }

        $payload = array_map(fn (ImportRow $row) => ['plex_path' => $row->plexPath, 'local_path' => $row->localPath === '' ? "\0" : $row->localPath, 'name' => $row->name], $rows);
        $checked = $this->proposals->check($connection, $payload);

        $bad = [];
        foreach ($checked as $position => $row) {
            if (! $row['state']->creatable() || $row['name_state'] !== NameState::Ok) {
                $bad[$position] = ['state' => $row['state'], 'name_state' => $row['name_state']];
            }
        }
        if ($bad !== []) {
            throw new ImportRejected($bad);
        }

        $plan = [];
        foreach ($rows as $row) {
            $clean = AbsolutePath::clean($row->localPath);
            $real = $this->rules->resolve($clean);
            if ($real === null) {
                throw new ImportRejected([], 'unreadable');
            }
            // The path was resolved once more after the check, and this is the value that is stored: it is
            // held against the closed and allowed folders itself, not on the word of the earlier answer.
            $this->refuse(count($plan), $clean, $real);
            $plan[] = ['real' => $real, 'clean' => $clean];
        }

        return $plan;
    }

    /**
     * @throws ImportRejected when the stored value is closed or not allowed
     */
    private function refuse(int $position, string $clean, string $real): void
    {
        $refusal = $this->rules->refusal($clean, $real);
        if ($refusal !== null) {
            throw new ImportRejected([$position => ['state' => $refusal, 'name_state' => NameState::Ok]]);
        }
    }

    /**
     * The change made inside the lock: the shares, their audit entries and the remembered pairs.
     *
     * @param  list<ImportRow>  $rows
     * @param  list<array{real: string, clean: string}>  $plan
     * @return list<MediaShare>
     */
    private function create(Actor $actor, Connection $connection, array $rows, array $plan, bool $remember): array
    {
        // First in the change of the guard: the account before the shares (ADR-0025).
        LiveSession::lockActor();
        $created = [];
        foreach ($rows as $position => $row) {
            $share = new MediaShare;
            $share->fill([
                'name' => $row->name,
                'site_type' => SiteType::Central,
                'root_path' => $plan[$position]['real'],
                'content_kind' => $row->kind->value,
            ]);
            $share->forceFill(['plex_connection_id' => $connection->getKey(), 'plex_section_key' => $row->sectionKey]);
            $share->save();
            $this->audit->record(AuditAction::MediaShareCreated, $actor, $share, [
                'share' => $share->name,
                'site' => SiteType::Central->value,
                'source' => 'plex',
                'connection' => $connection->slug,
            ]);
            $created[] = $share;
        }

        if ($remember) {
            $this->remember($actor, $connection, $rows, $plan);
        }

        $this->barrier->reached('media-share.root-check');

        return $created;
    }

    /**
     * Keeps the pair behind every row whose folder here is not what the stored pairs say, as the shortest
     * pair that explains it. A row that equals the path of Plex needs no pair.
     *
     * @param  list<ImportRow>  $rows
     * @param  list<array{real: string, clean: string}>  $plan
     */
    private function remember(Actor $actor, Connection $connection, array $rows, array $plan): void
    {
        $pairs = [];
        foreach ($rows as $position => $row) {
            try {
                $plex = AbsolutePath::clean($row->plexPath);
            } catch (InvalidMediaShare) {
                continue;
            }
            $local = $plan[$position]['clean'];
            if ($plex === $local || $this->translator->apply((int) $connection->getKey(), $plex) === $local) {
                continue;
            }
            $pair = PlexPathTranslator::derive($plex, $local);
            if ($pair['from'] !== $pair['to'] && strlen($pair['from']) <= PlexPathTranslator::MAX_PREFIX && strlen($pair['to']) <= PlexPathTranslator::MAX_PREFIX) {
                $pairs[$pair['from']] = $pair['to'];
            }
        }
        if ($pairs === []) {
            return;
        }

        foreach ($pairs as $from => $to) {
            PlexImportPrefix::query()->updateOrCreate(
                ['connection_id' => $connection->getKey(), 'plex_prefix' => $from],
                ['local_prefix' => $to, 'created_by' => $actor->type === Actor::USER ? $actor->id : null],
            );
        }
        $this->audit->record(AuditAction::PlexImportPrefixSet, $actor, $connection, [
            'connection' => $connection->slug,
            'count' => PlexImportPrefix::query()->where('connection_id', $connection->getKey())->count(),
        ]);
    }

    /**
     * The check made inside the lock, on the database only: no other share has the root of one of the new
     * ones, and the connection has no more pairs than it may.
     *
     * @param  list<MediaShare>  $shares
     * @param  list<array{real: string, clean: string}>  $plan
     */
    private function holds(Connection $connection, array $shares, array $plan, ImportRejected $violation): bool
    {
        $rows = [];
        foreach ($shares as $position => $share) {
            // Once more, in the lock and right before the write is committed, on the value that is stored.
            $refusal = $this->rules->refusal($plan[$position]['clean'], $plan[$position]['real']);
            if ($refusal !== null) {
                $rows[$position] = ['state' => $refusal, 'name_state' => NameState::Ok];

                continue;
            }
            if (MediaShareRootRules::sameRootInDatabase($plan[$position]['real'], (int) $share->getKey())) {
                $rows[$position] = ['state' => FolderState::AlreadyShare, 'name_state' => NameState::Ok];
            }
        }
        if ($rows !== []) {
            $violation->with($rows);

            return false;
        }

        if (PlexImportPrefix::query()->where('connection_id', $connection->getKey())->count() > PlexPathTranslator::MAX_PAIRS) {
            $violation->with([], 'prefix_limit');

            return false;
        }

        return true;
    }

    /**
     * @param  list<ImportRow>  $rows
     * @return array<int, array{state: FolderState, name_state: NameState}>
     */
    private function nameConflicts(array $rows): array
    {
        $taken = $this->proposals->takenNames();
        $conflicts = [];
        foreach ($rows as $position => $row) {
            if (isset($taken[mb_strtolower($row->name)])) {
                $conflicts[$position] = ['state' => FolderState::Readable, 'name_state' => NameState::Taken];
            }
        }

        return $conflicts;
    }
}
