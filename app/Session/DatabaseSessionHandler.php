<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use Illuminate\Session\DatabaseSessionHandler as FrameworkHandler;

/**
 * The framework's handler of the sessions table, with a write and a delete that hold only while the row still carries
 * what was read (ADR-0043). No lock is needed then: whoever comes second finds another row, or none, and reads again.
 */
final class DatabaseSessionHandler extends FrameworkHandler
{
    /** Writes $data when $id still stores $expected (as read()); false when it changed or is gone. */
    public function replace(string $id, string $expected, string $data): bool
    {
        return $this->getQuery()->where('id', $id)->where('payload', base64_encode($expected))->update($this->getDefaultPayload($data)) > 0;
    }

    /** Deletes $id when it still stores $expected; false when it changed or is gone. */
    public function destroyUnchanged(string $id, string $expected): bool
    {
        return $this->getQuery()->where('id', $id)->where('payload', base64_encode($expected))->delete() > 0;
    }
}
