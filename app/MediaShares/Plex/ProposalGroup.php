<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

/**
 * What one Plex server offers (task 22b): its libraries with their folders, or the class of the error
 * that kept it from answering (never what the server said), and the pairs remembered for it.
 */
final readonly class ProposalGroup
{
    /**
     * @param  array{id: int, slug: string, name: string}  $connection
     * @param  list<ProposalLibrary>  $libraries
     * @param  list<array{id: int, from: string, to: string}>  $prefixes
     */
    public function __construct(
        public array $connection,
        public array $libraries,
        public ?string $error,
        public array $prefixes,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'connection' => $this->connection,
            'libraries' => array_map(fn (ProposalLibrary $library) => $library->toArray(), $this->libraries),
            'error' => $this->error,
            'prefixes' => $this->prefixes,
        ];
    }
}
