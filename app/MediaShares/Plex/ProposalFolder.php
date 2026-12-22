<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

/**
 * One folder of a Plex library as the import offers it (task 22b): the folder as Plex names
 * it, the folder here that was worked out (or none), where that came from, what is wrong with it
 * and the default name. Nothing here is ticked: a tick is always a decision.
 */
final readonly class ProposalFolder
{
    /**
     * @param  'stored'|'identity'|'manual'|'none'  $source
     */
    public function __construct(
        public string $plexPath,
        public ?string $localPath,
        public string $source,
        public FolderState $state,
        public string $suggestedName,
        public NameState $nameState,
        public ?string $existingShare,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'plex_path' => $this->plexPath,
            'local_path' => $this->localPath,
            'source' => $this->source,
            'state' => $this->state->value,
            'suggested_name' => $this->suggestedName,
            'name_state' => $this->nameState->value,
            'existing_share' => $this->existingShare,
        ];
    }
}
