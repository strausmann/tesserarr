<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use Illuminate\Session\DatabaseSessionHandler as FrameworkHandler;
use stdClass;

/**
 * The framework's handler of the sessions table, with a write that holds only while the row still carries what was
 * read, and a delete that hands out what it deleted (ADR-0043). No lock is needed then: of two requests, the one
 * that comes second finds another row, or none.
 */
final class DatabaseSessionHandler extends FrameworkHandler
{
    /** Writes $data when $id still stores $expected (as read()); false when it changed or is gone. */
    public function replace(string $id, string $expected, string $data): bool
    {
        return $this->getQuery()->where('id', $id)->where('payload', base64_encode($expected))->update($this->getDefaultPayload($data)) > 0;
    }

    /** Deletes $id and returns what it stored, in one statement: '' when this call deleted no live session. */
    public function take(string $id): string
    {
        $table = $this->getQuery()->getGrammar()->wrapTable($this->table);
        $row = $this->connection->selectOne("delete from {$table} where id = ? returning payload, last_activity", [$id], false);

        return $row instanceof stdClass && ! $this->expired($row) && isset($row->payload) ? (string) base64_decode((string) $row->payload) : '';
    }
}
