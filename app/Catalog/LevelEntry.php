<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

use Carbon\CarbonInterface;

/**
 * One folder of a level as an account sees it. A folder that only lies on the
 * way to a grant (`visibility` = path) shows its name and nothing else: its
 * size, counts and time say something about folders the account may not see.
 *
 * `rule` is the state of the rules on the folder and is filled only for an
 * account that keeps the rules (LevelBrowser, $withRules): `none`, `all` (a
 * default grant covers it), `users` (individual grants, named in `users`) or
 * `partial` (only something inside it is granted).
 */
final readonly class LevelEntry
{
    /**
     * @param  'full'|'path'  $visibility
     * @param  array{state: 'none'|'all'|'users'|'partial', users: list<string>}|null  $rule
     */
    public function __construct(
        public string $name,
        public string $path,
        public string $visibility,
        public ?int $sizeBytes,
        public ?int $entryCount,
        public ?int $childFolderCount,
        public ?CarbonInterface $mtime,
        public ?array $rule,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'path' => $this->path,
            'visibility' => $this->visibility,
            'size_bytes' => $this->sizeBytes,
            'entry_count' => $this->entryCount,
            'child_folder_count' => $this->childFolderCount,
            'mtime' => $this->mtime?->toIso8601String(),
            'rule' => $this->rule,
        ];
    }
}
