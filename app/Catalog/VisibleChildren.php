<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Catalog;

/**
 * What GrantGate::visibleChildren() lets an account see of the children of
 * one folder: per name `full` (inside a grant) or `path` (on the way to a
 * deeper grant: the name, nothing of its content). Names without an entry
 * are not visible and must not be mentioned.
 */
final readonly class VisibleChildren
{
    public const FULL = 'full';

    public const PATH = 'path';

    /**
     * @param  array<string, self::FULL|self::PATH>  $visibility  by child name
     */
    public function __construct(private array $visibility) {}

    /** @return self::FULL|self::PATH|null */
    public function of(string $name): ?string
    {
        return $this->visibility[$name] ?? null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map('strval', array_keys($this->visibility));
    }

    /** @return array<string, self::FULL|self::PATH> */
    public function toArray(): array
    {
        return $this->visibility;
    }
}
