<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Console\Support\TerminalText;

/** What a reconciliation did, and the lines the operator reads. */
final readonly class RestoreOutcome
{
    public function __construct(
        public EndedAccess $ended,
        public ?CarryOverResult $carried,
    ) {}

    /** @return list<array{0: 'line'|'warn', 1: string}> */
    public function lines(bool $preview = false): array
    {
        $lines = [['line', ($preview ? 'A restore would end: ' : 'Ended in the restored database: ').$this->ended->summary()]];
        $lines[] = ['line', $preview ? 'Everybody would have to sign in again.' : 'Everybody has to sign in again.'];
        $carried = $this->carried;
        if ($carried === null) {
            return $lines;
        }
        if ($carried->notCompared !== null) {
            $lines[] = ['warn', sprintf('Not compared with the current database: %s.', $carried->notCompared)];
            $lines[] = ['warn', 'Tokens, satellites and accounts revoked, locked or removed since the backup are back. Check them by hand.'];

            return $lines;
        }

        $found = [];
        foreach ($carried->accesses as $row) {
            $found[] = sprintf('  API token revoked again: #%d "%s" (account #%d)', $row['id'], TerminalText::safe($row['name']), $row['owner']);
        }
        foreach ($carried->satellites as $row) {
            $found[] = sprintf('  Satellite revoked again: #%d "%s"', $row['id'], TerminalText::safe($row['name']));
        }
        foreach ($carried->locked as $row) {
            $found[] = sprintf('  Account locked again: #%d %s', $row['id'], TerminalText::safe($row['username']));
        }
        foreach ($carried->returned as $row) {
            $found[] = sprintf('  Account removed since the backup, back and locked: #%d %s', $row['id'], TerminalText::safe($row['username']));
        }
        $lines[] = ['line', $found === [] ? 'Nothing was revoked, locked or removed since the backup.' : ($preview ? 'Would be taken over from the current database:' : 'Taken over from the current database:')];
        foreach ($found as $line) {
            $lines[] = ['line', $line];
        }
        foreach ($carried->leftOpen as $row) {
            $lines[] = ['warn', sprintf(
                'WARNING: #%d %s was locked or removed since the backup and is NOT locked: no other active operator would be left. Check this account now.',
                $row['id'],
                TerminalText::safe($row['username']),
            )];
        }
        foreach ($carried->rights as $row) {
            $lines[] = ['warn', sprintf(
                'Check by hand, not changed: #%d %s has rights again that were taken since the backup (role now: %s; in the current database: %s).',
                $row['id'],
                TerminalText::safe($row['username']),
                TerminalText::safe($row['roles']),
                TerminalText::safe($row['before']),
            )];
        }

        return $lines;
    }
}
