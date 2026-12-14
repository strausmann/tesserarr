<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Indexing;

/** What one IndexWriter::apply changed: folders written (new or updated) and folders removed. */
final readonly class IndexDelta
{
    public function __construct(public int $upserted = 0, public int $removed = 0) {}

    public function plus(self $other): self
    {
        return new self($this->upserted + $other->upserted, $this->removed + $other->removed);
    }
}
