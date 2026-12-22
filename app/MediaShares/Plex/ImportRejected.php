<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\MediaShares\Plex;

use RuntimeException;

/**
 * The import creates nothing (task 22b). `rows` names, per row index, what is wrong; the
 * message carries no path and no name.
 */
final class ImportRejected extends RuntimeException
{
    /**
     * @param  array<int, array{state: FolderState, name_state: NameState}>  $rows
     */
    public function __construct(private array $rows = [], private string $reason = 'rows')
    {
        parent::__construct('The selection was refused ('.$reason.').');
    }

    /** @return array<int, array{state: FolderState, name_state: NameState}> */
    public function rows(): array
    {
        return $this->rows;
    }

    /** `rows` (some rows are wrong), `empty`, `too_many`, `unreadable`, `prefix_limit`, `unknown_library` or `plex_unavailable`. */
    public function reason(): string
    {
        return $this->reason;
    }

    /** @param array<int, array{state: FolderState, name_state: NameState}> $rows */
    public function with(array $rows, string $reason = 'rows'): self
    {
        $this->rows = $rows;
        $this->reason = $reason;

        return $this;
    }
}
