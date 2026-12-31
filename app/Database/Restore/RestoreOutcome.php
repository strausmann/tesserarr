<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Database\Restore;

use App\Console\Support\TerminalText;

/** What a reconciliation did, and the lines the operator reads. */
final readonly class RestoreOutcome
{
    /** A password does not stand in for a second factor (ADR-0029). */
    private const WITH_PASSKEY = 'For a lost second factor, redeem the link with a new passkey, not with a password.';

    public function __construct(
        public EndedAccess $ended,
        public ?CarryOverResult $carried,
        public ?UncomparedKeys $keys = null,
    ) {}

    /** @return list<array{0: 'line'|'warn', 1: string}> */
    public function lines(bool $preview = false): array
    {
        $lines = [['line', ($preview ? 'A restore would end: ' : 'Ended in the restored database: ').$this->ended->summary()]];
        $lines[] = ['line', $preview ? 'Everybody would have to sign in again.' : 'Everybody has to sign in again.'];
        $carried = $this->carried;
        foreach ($this->keys?->lines($preview) ?? [] as $line) {
            $lines[] = ['warn', $line];
        }
        if ($carried === null) {
            return $lines;
        }
        if ($carried->notCompared !== null) {
            $lines[] = ['warn', sprintf('Not compared with the current database: %s.', $carried->notCompared)];
            $lines[] = ['warn', $preview
                ? 'A restore would refuse without --without-comparison; with it, tokens, satellites and accounts revoked, locked or removed since the backup would be back.'
                : 'Tokens, satellites and accounts revoked, locked or removed since the backup are back. Check them by hand.'];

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
        foreach ($carried->switchedOff as $row) {
            $found[] = sprintf(match ($row['why']) {
                'off' => '  Switched off again: %s',
                'removed' => '  Switched off, removed since the backup: %s',
                'issuer' => '  Switched off, its issuer changed since the backup: %s',
            }, TerminalText::safe($row['what']));
        }
        foreach ($carried->keys as $row) {
            $found[] = sprintf(
                match ($row['why']) {
                    'removed' => '  PGP key taken out, removed since the backup: #%d %s%s',
                    'replaced' => '  PGP key of today taken over, replaced since the backup: #%d %s%s',
                    'added' => '  PGP key of today taken over, set up since the backup: #%d %s%s',
                    'held' => '  Unencrypted mail held back: #%d %s%s. The Account page of the account says how to end that.',
                },
                $row['id'],
                TerminalText::safe($row['username']),
                // Of the key of the backup, the one that does not come back.
                $row['fingerprint'] === null ? '' : ' (key of the backup: '.$row['fingerprint'].')',
            );
        }
        foreach ($carried->addresses as $row) {
            $found[] = sprintf(match ($row['why']) {
                'taken_over' => '  Account address of today taken over: #%d %s',
                'removed' => '  Account address of the backup taken out, none is confirmed today: #%d %s',
                'unconfirmed' => '  Account address not confirmed any more, it could not be compared: #%d %s',
            }, $row['id'], TerminalText::safe($row['username']));
        }
        foreach ($carried->signInsOff as $row) {
            $found[] = sprintf('  Sign-ins switched off again after a recovery: #%d %s (%d)', $row['id'], TerminalText::safe($row['username']), $row['count']);
        }
        foreach ($carried->allowedSince as $row) {
            $found[] = sprintf('  Sign-ins allowed again since the backup, switched off as the backup holds them: #%d %s (%d)', $row['id'], TerminalText::safe($row['username']), $row['count']);
        }
        if ($carried->withheldAgain) {
            $found[] = '  Mail without a PGP key is withheld again';
        }
        if ($found !== []) {
            $lines[] = ['line', $preview ? 'Would be taken over from the current database:' : 'Taken over from the current database:'];
            foreach ($found as $line) {
                $lines[] = ['line', $line];
            }
        } elseif ([$carried->leftOpen, $carried->rights, $carried->returning, $carried->keptOn, $carried->loosened, $carried->pendingLost, $carried->noWayIn] === [[], [], [], [], [], [], []] && $carried->wayBack === null) {
            $lines[] = ['line', 'Nothing was revoked, locked or removed since the backup.'];
        }
        foreach ($carried->leftOpen as $row) {
            $lines[] = ['warn', sprintf(
                'WARNING: #%d %s was %s since the backup and %s open as the only operator, so that somebody can run the instance. Check its password, second factors and identities now.',
                $row['id'],
                TerminalText::safe($row['username']),
                $row['removed'] ? 'removed' : 'locked',
                $preview ? 'would stay' : 'stays',
            )];
        }
        foreach ($carried->pendingLost as $row) {
            $lines[] = ['warn', sprintf(
                'Check by hand: #%d %s was recovered after the backup was taken, and the new way of that recovery is not in the backup.',
                $row['id'],
                TerminalText::safe($row['username']),
            )];
        }
        foreach ($carried->noWayIn as $row) {
            $lines[] = ['warn', sprintf(
                'WARNING: #%d %s %s no way to sign in left; what a recovery switched off stays off. A recovery link lets them in:',
                $row['id'],
                TerminalText::safe($row['username']),
                $preview ? 'would have' : 'has',
            )];
            $lines[] = ['line', '      '.$row['command']];
        }
        foreach ($carried->rights as $row) {
            $lines[] = ['warn', sprintf(
                'Check by hand, not changed: #%d %s %s rights again that were taken since the backup (role now: %s; in the current database: %s).',
                $row['id'],
                TerminalText::safe($row['username']),
                $preview ? 'would have' : 'has',
                TerminalText::safe($row['roles']),
                TerminalText::safe($row['before']),
            )];
        }
        if ($carried->returning !== []) {
            $lines[] = ['warn', $preview ? 'Would come back and is not changed, check by hand:' : 'Came back and was not changed, check by hand:'];
            foreach ($carried->returning as $row) {
                $lines[] = ['warn', sprintf(
                    '  %s%s: %s. %s',
                    $row['id'] === null ? '' : '#'.$row['id'].' ',
                    TerminalText::safe($row['username']),
                    TerminalText::safe($row['what']),
                    TerminalText::safe($row['remedy']),
                )];
                if ($row['command'] !== null) {
                    // On a line of its own, built from fixed words and numbers only.
                    $lines[] = ['line', '      '.$row['command']];
                }
            }
        }
        foreach ($carried->keptOn as $row) {
            $lines[] = ['warn', sprintf(
                'WARNING: %s %s since the backup and %s ON: no active operator could sign in without it. Check it now.',
                TerminalText::safe($row['what']),
                match ($row['why']) {
                    'off' => 'was switched off',
                    'removed' => 'was removed',
                    'issuer' => 'has had its issuer changed',
                },
                $preview ? 'would stay' : 'STAYS',
            )];
        }
        if ($carried->wayBack !== null) {
            $lines[] = ['warn', sprintf(
                'WARNING: no active operator %s sign in to the restored database. The way back:',
                $preview ? 'would be able to' : 'can',
            )];
            $lines[] = ['line', '      '.$carried->wayBack];
            $lines[] = ['warn', self::WITH_PASSKEY];
        }
        foreach ($carried->factorChanged as $row) {
            $lines[] = ['warn', sprintf('If #%d %s cannot pass the second factor:', $row['id'], TerminalText::safe($row['username']))];
            $lines[] = ['line', '      '.$row['command']];
            $lines[] = ['warn', self::WITH_PASSKEY];
        }
        foreach ($carried->loosened as $what) {
            $lines[] = ['warn', sprintf('Check by hand, not changed: %s.', TerminalText::safe($what))];
        }

        return $lines;
    }
}
