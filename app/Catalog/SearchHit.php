<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

/** A folder a search found: its path, name and the state of the rules on it. */
final readonly class SearchHit
{
    /**
     * @param  array{state: 'none'|'all'|'users'|'partial', users: list<string>}  $rule
     */
    public function __construct(
        public string $path,
        public string $name,
        public int $sizeBytes,
        public array $rule,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['path' => $this->path, 'name' => $this->name, 'size_bytes' => $this->sizeBytes, 'rule' => $this->rule];
    }
}
