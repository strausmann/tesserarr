<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

use App\Connections\Connection;
use App\Connections\Plex\PlexLibrary;
use App\Connections\Plex\PlexReader;
use App\Connections\Plex\PlexUnavailable;
use App\MediaShares\AbsolutePath;
use App\MediaShares\ContentKind;
use App\MediaShares\InvalidMediaShare;
use App\MediaShares\MediaShare;
use App\MediaShares\MediaShareRootRules;

/**
 * What the import from Plex offers and what it says about a selection (task 22b). The server alone
 * translates and checks: the page has no logic of its own for the longest pair or for a rule, it asks
 * `check` (debounced) and shows the answer. Every comparison is on the real path, never on the text,
 * and no answer carries what the file system said.
 */
final class ShareProposals
{
    public function __construct(
        private readonly PlexReader $plex,
        private readonly PlexPathTranslator $translator,
        private readonly MediaShareRootRules $rules,
    ) {}

    /** The libraries of one server with their folders, one row per folder; a server that cannot be read is a group with its error class. */
    public function forConnection(Connection $connection): ProposalGroup
    {
        $info = ['id' => (int) $connection->getKey(), 'slug' => $connection->slug, 'name' => $connection->name];
        $prefixes = $this->translator->pairs((int) $connection->getKey());

        try {
            $libraries = $this->plex->libraries($connection);
        } catch (PlexUnavailable $unavailable) {
            return new ProposalGroup($info, [], $unavailable->errorClass, $prefixes);
        }

        $index = $this->rules->index();
        $taken = $this->takenNames();
        $result = [];
        foreach ($libraries as $library) {
            $result[] = new ProposalLibrary(
                $library->key,
                $library->title,
                $library->type,
                self::kindOf($library->type),
                $this->foldersOf($library, (int) $connection->getKey(), $index, $taken),
            );
        }

        return new ProposalGroup($info, $result, null, $prefixes);
    }

    /**
     * The keys of the libraries the server lists now: an import row may name only one of them as its origin.
     *
     * @return list<string>
     *
     * @throws PlexUnavailable
     */
    public function libraryKeys(Connection $connection): array
    {
        return array_map(fn ($library) => $library->key, $this->plex->libraries($connection));
    }

    /**
     * The state of the rows of a selection: the folder here (worked out from the pairs, with $draft laid over
     * them, when the row has none), its state and the state of its name. Two rows of the selection with one
     * real path, or one name, block each other.
     *
     * @param  list<array{plex_path: string, local_path: string|null, name: string|null, selected?: bool}>  $rows
     * @param  list<array{from: string, to: string}>  $draft
     * @return list<array{local_path: string|null, source: 'stored'|'identity'|'manual'|'none', state: FolderState, name_state: NameState, existing_share: string|null, plex_path: string}>
     */
    public function check(Connection $connection, array $rows, array $draft = []): array
    {
        $index = $this->rules->index();
        $taken = $this->takenNames();

        $evaluated = [];
        $states = [];
        $reals = [];
        foreach ($rows as $position => $row) {
            $folder = $this->evaluate($row['plex_path'], $row['local_path'], (int) $connection->getKey(), $draft, $index);
            $evaluated[$position] = $folder;
            $states[$position] = $folder['state'];
            if (($row['selected'] ?? true) && $folder['state']->creatable() && $folder['real'] !== null) {
                $reals[$folder['real']][] = $position;
            }
        }
        foreach ($reals as $positions) {
            if (count($positions) > 1) {
                foreach ($positions as $position) {
                    $states[$position] = FolderState::DuplicateInRequest;
                }
            }
        }

        $counts = [];
        foreach ($rows as $row) {
            if (! ($row['selected'] ?? true)) {
                continue;
            }
            $key = mb_strtolower(trim((string) ($row['name'] ?? '')));
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $result = [];
        foreach ($rows as $position => $row) {
            $name = (string) ($row['name'] ?? '');
            $result[] = [
                'plex_path' => $row['plex_path'],
                'local_path' => $evaluated[$position]['local'],
                'source' => $evaluated[$position]['source'],
                'state' => $states[$position],
                'name_state' => self::nameState($name, $taken, $counts),
                'existing_share' => $evaluated[$position]['existing'],
            ];
        }

        return $result;
    }

    /**
     * @param  list<array{from: string, to: string}>  $draft
     * @param  list<array{share: MediaShare, real: string}>  $index
     * @return array{local: string|null, source: 'stored'|'identity'|'manual'|'none', state: FolderState, existing: string|null, real: string|null}
     */
    public function evaluate(string $plexPath, ?string $localInput, int $connectionId, array $draft, array $index): array
    {
        try {
            $plex = AbsolutePath::clean($plexPath);
        } catch (InvalidMediaShare) {
            return ['local' => null, 'source' => 'none', 'state' => FolderState::Invalid, 'existing' => null, 'real' => null];
        }

        /** @var 'stored'|'identity'|'manual' $source */
        $source = 'manual';
        $local = $localInput === null || trim($localInput) === '' ? null : $localInput;
        if ($local === null) {
            // A folder Plex names that this server can read at the same path comes first (ADR-0020, rule 4): an old
            // stored pair must not hide it, nor point at another folder. Then the longest stored pair, then nothing.
            $translated = $this->rules->resolve($plex) === null ? $this->translator->apply($connectionId, $plex, $draft) : null;
            if ($translated !== null) {
                $local = $translated;
                $source = 'stored';
            } else {
                // No pair matches: the path of Plex itself is only a prefill, offered when this server can read it.
                $source = 'identity';
                $local = $plex;
            }
        }

        try {
            $clean = AbsolutePath::clean($local);
        } catch (InvalidMediaShare) {
            return ['local' => $local, 'source' => $source, 'state' => FolderState::Invalid, 'existing' => null, 'real' => null];
        }

        $real = $this->rules->resolve($clean);
        if ($source === 'identity' && $real === null) {
            return ['local' => null, 'source' => 'none', 'state' => FolderState::Unmapped, 'existing' => null, 'real' => null];
        }

        $refusal = $this->rules->refusal($clean, $real);
        if ($refusal !== null) {
            return ['local' => $clean, 'source' => $source, 'state' => $refusal, 'existing' => null, 'real' => $real];
        }
        if ($real === null) {
            return ['local' => $clean, 'source' => $source, 'state' => FolderState::Unreadable, 'existing' => null, 'real' => null];
        }

        $relation = $this->rules->relate($index, $real);
        if ($relation['same'] !== null) {
            return ['local' => $clean, 'source' => $source, 'state' => FolderState::AlreadyShare, 'existing' => $relation['same']->name, 'real' => $real];
        }
        if ($relation['overlapping'] !== null) {
            return ['local' => $clean, 'source' => $source, 'state' => FolderState::OverlapsShare, 'existing' => $relation['overlapping']->name, 'real' => $real];
        }

        return ['local' => $clean, 'source' => $source, 'state' => FolderState::Readable, 'existing' => null, 'real' => $real];
    }

    /** What a library of this Plex type usually holds. */
    public static function kindOf(string $type): ContentKind
    {
        return match ($type) {
            'movie' => ContentKind::Movies,
            'show' => ContentKind::Series,
            'artist' => ContentKind::Music,
            default => ContentKind::Other,
        };
    }

    /**
     * @param  array<string, true>  $taken
     * @param  array<string, int>  $counts
     */
    public static function nameState(string $name, array $taken, array $counts = []): NameState
    {
        if (! ShareName::valid($name)) {
            return NameState::Invalid;
        }
        $key = mb_strtolower($name);
        if (isset($taken[$key])) {
            return NameState::Taken;
        }

        return ($counts[mb_strtolower(trim($name))] ?? 0) > 1 ? NameState::DuplicateInRequest : NameState::Ok;
    }

    /** @return array<string, true> the names of the shares that exist, lower case */
    public function takenNames(): array
    {
        $taken = [];
        foreach (MediaShare::query()->pluck('name') as $name) {
            $taken[mb_strtolower((string) $name)] = true;
        }

        return $taken;
    }

    /**
     * @param  list<array{share: MediaShare, real: string}>  $index
     * @param  array<string, true>  $taken
     * @return list<ProposalFolder>
     */
    private function foldersOf(PlexLibrary $library, int $connectionId, array $index, array $taken): array
    {
        $several = count($library->locations) > 1;
        $folders = [];
        foreach ($library->locations as $location) {
            $folder = $this->evaluate($location, null, $connectionId, [], $index);
            $name = $this->defaultName($library, $several ? self::lastSegment($location) : null);
            $folders[] = new ProposalFolder(
                $location,
                $folder['local'],
                $folder['source'],
                $folder['state'],
                $name,
                self::nameState($name, $taken),
                $folder['existing'],
            );
        }

        return $folders;
    }

    /** The default name: the title, with the name of the folder behind it when the library has several; the fallback when nothing is left. */
    private function defaultName(PlexLibrary $library, ?string $folder): string
    {
        $title = ShareName::clean($library->title);
        $name = $folder === null || $folder === '' ? $title : ShareName::clean($title.' ('.$folder.')');

        return $name === '' ? ShareName::clean(__('media_shares.plex.fallback_name', ['key' => $library->key])) : $name;
    }

    private static function lastSegment(string $path): string
    {
        $parts = preg_split('#[/\\\\]+#', rtrim($path, '/\\')) ?: [];

        return (string) end($parts);
    }
}
