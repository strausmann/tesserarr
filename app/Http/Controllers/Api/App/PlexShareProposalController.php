<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\App;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Connections\Connection;
use App\Connections\ConnectionKind;
use App\Http\Controllers\Controller;
use App\MediaShares\ContentKind;
use App\MediaShares\InvalidMediaShare;
use App\MediaShares\Plex\ImportRejected;
use App\MediaShares\Plex\ImportRow;
use App\MediaShares\Plex\PlexImportPrefix;
use App\MediaShares\Plex\PlexPathTranslator;
use App\MediaShares\Plex\PlexShareImporter;
use App\MediaShares\Plex\ShareProposals;
use App\Mfa\LiveSession;
use App\Models\User;
use App\Setup\ReturnPath;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Media shares from the libraries of a Plex server (task 22b): the proposal of one server, the
 * check of a selection, the creation of the ticked rows and the removal of a remembered pair.
 * Every route needs `shares.manage`. Plex is asked with the token of the connection, which never
 * leaves the server; an answer names a path only to the one who may create the share, and never
 * what the server or the file system said.
 */
final class PlexShareProposalController extends Controller
{
    public function __construct(
        private readonly ShareProposals $proposals,
        private readonly PlexShareImporter $importer,
        private readonly PlexPathTranslator $translator,
        private readonly AuditLogger $audit,
    ) {}

    /** The libraries of one server with a row per folder. One call asks one server only. */
    public function show(string $slug): JsonResponse
    {
        return response()->json($this->proposals->forConnection($this->plex($slug))->toArray());
    }

    /**
     * The state of the rows of a selection, with the pairs of $draft laid over the stored ones for this call.
     * Reads only; it is a directory oracle for those who may create shares, as the form made by hand is.
     */
    public function check(Request $request, string $slug): JsonResponse
    {
        $connection = $this->plex($slug);
        $valid = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:100'],
            'rows.*.plex_path' => ['required', 'string', 'max:4096'],
            'rows.*.local_path' => ['nullable', 'string', 'max:4096'],
            'rows.*.name' => ['nullable', 'string', 'max:255'],
            'rows.*.selected' => ['sometimes', 'boolean'],
            'draft' => ['sometimes', 'array', 'max:'.PlexPathTranslator::MAX_PAIRS],
            'draft.*.from' => ['required', 'string', 'max:'.PlexPathTranslator::MAX_PREFIX],
            'draft.*.to' => ['required', 'string', 'max:'.PlexPathTranslator::MAX_PREFIX],
        ]);

        $rows = array_map(fn (array $row) => [
            'plex_path' => (string) $row['plex_path'],
            'local_path' => isset($row['local_path']) ? (string) $row['local_path'] : null,
            'name' => isset($row['name']) ? trim((string) $row['name']) : null,
            'selected' => (bool) ($row['selected'] ?? true),
        ], array_values($valid['rows']));
        $draft = array_map(fn (array $pair) => ['from' => (string) $pair['from'], 'to' => (string) $pair['to']], array_values($valid['draft'] ?? []));

        $answer = [];
        foreach ($this->proposals->check($connection, $rows, $draft) as $position => $row) {
            $answer[] = [
                'local_path' => $row['local_path'],
                'source' => $row['source'],
                'state' => $row['state']->value,
                'name_state' => $row['name_state']->value,
                'existing_share' => $row['existing_share'],
                'pair' => $this->offer($connection, $rows[$position], $row['local_path']),
            ];
        }

        return response()->json(['rows' => $answer]);
    }

    /** Creates the shares of the ticked rows, all or none. */
    public function store(Request $request, string $slug, #[CurrentUser] User $actor): JsonResponse
    {
        $connection = $this->plex($slug);
        $valid = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.PlexShareImporter::MAX_ROWS],
            'rows.*.section_key' => ['required', 'string', 'min:1', 'max:20'],
            'rows.*.plex_path' => ['required', 'string', 'max:4096'],
            'rows.*.local_path' => ['required', 'string', 'max:4096'],
            'rows.*.name' => ['required', 'string', 'max:255'],
            'rows.*.kind' => ['required', 'string', Rule::in(ContentKind::values())],
            'remember' => ['sometimes', 'boolean'],
            'return' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $rows = array_map(fn (array $row) => new ImportRow(
            (string) $row['section_key'],
            (string) $row['plex_path'],
            (string) $row['local_path'],
            trim((string) $row['name']),
            ContentKind::from((string) $row['kind']),
        ), array_values($valid['rows']));

        try {
            $created = $this->importer->import(Actor::user($actor), $connection, $rows, (bool) ($valid['remember'] ?? false));
        } catch (ImportRejected $rejected) {
            return response()->json([
                'error' => 'selection_refused',
                'reason' => $rejected->reason(),
                'rows' => array_map(
                    fn (array $row) => ['state' => $row['state']->value, 'name_state' => $row['name_state']->value],
                    $rejected->rows(),
                ),
            ], 422);
        }

        return response()->json([
            'created' => count($created),
            'shares' => array_map(fn ($share) => ['id' => $share->id, 'name' => $share->name], $created),
            // Only a path the server accepts as a way back; the page navigates there itself.
            'redirect' => ReturnPath::parse($valid['return'] ?? null),
        ], 201);
    }

    /** Takes one remembered pair away; without that a wrong pair would stay for good. */
    public function forget(string $slug, int $prefix, #[CurrentUser] User $actor): JsonResponse
    {
        $connection = $this->plex($slug);

        DB::transaction(function () use ($connection, $prefix, $actor): void {
            LiveSession::lockActor();
            $row = PlexImportPrefix::query()->where('connection_id', $connection->getKey())->whereKey($prefix)->firstOrFail();
            $row->delete();
            $this->audit->record(AuditAction::PlexImportPrefixRemoved, Actor::user($actor), $connection, [
                'connection' => $connection->slug,
                'count' => PlexImportPrefix::query()->where('connection_id', $connection->getKey())->count(),
            ]);
        }, 3);

        return response()->json(['prefixes' => $this->translator->pairs((int) $connection->getKey())]);
    }

    private function plex(string $slug): Connection
    {
        return Connection::query()->where('kind', ConnectionKind::Plex->value)->where('slug', $slug)->firstOrFail();
    }

    /**
     * The pair the page may offer after the folder of a row was typed: only when the typed folder differs from what the
     * pairs say, and only when it is a clean path.
     *
     * @param  array{plex_path: string, local_path: string|null, name: string|null}  $row
     *                                                                                     The pair a typed path would teach. It is worked out against the stored pairs only, never against the draft: the
     *                                                                                     draft holds the pairs the page already took, and an answer that dropped them would be asked for again.
     * @return array{from: string, to: string}|null
     */
    private function offer(Connection $connection, array $row, ?string $local): ?array
    {
        if ($row['local_path'] === null || trim($row['local_path']) === '' || $local === null) {
            return null;
        }
        try {
            $pair = PlexPathTranslator::derive($row['plex_path'], $local);
        } catch (InvalidMediaShare) {
            return null;
        }
        if ($pair['from'] === $pair['to'] || $this->translator->apply((int) $connection->getKey(), $row['plex_path'], []) === $local) {
            return null;
        }

        return $pair;
    }
}
