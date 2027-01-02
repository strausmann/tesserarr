<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Decision records are replaced, never amended (docs/decisions/README.md,
// "Rules"). The records are checked as text; whether a record is written in
// English is not: every cheap detector also flags quoted names and labels.

/** Records written before the rule, with a section "History". They are never changed, so they stay as they are. */
const RECORDS_WITH_HISTORY = ['0001', '0002', '0003', '0004', '0005', '0006', '0007', '0008', '0009', '0010', '0011'];

/** Records written before the rule, that revise another one or were revised. */
const RECORDS_WITH_REVISIONS = ['0001', '0003', '0004', '0007', '0010', '0015', '0016'];

/** @return array<string, string> file name => content */
function decisionRecords(): array
{
    $records = [];

    foreach (glob(dirname(__DIR__, 3).'/docs/decisions/[0-9]*.md') ?: [] as $path) {
        $records[basename($path)] = (string) file_get_contents($path);
    }

    return $records;
}

function decisionRegistry(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/docs/decisions/README.md');
}

/** The value of a header line, continuation lines included; null when the line is missing. */
function recordHeader(string $record, string $field): ?string
{
    if (preg_match('/^- \*\*'.preg_quote($field, '/').':\*\*(.*(?:\n[ \t]+\S.*)*)$/m', $record, $match) !== 1) {
        return null;
    }

    return trim((string) preg_replace('/\s+/', ' ', $match[1]));
}

/** @return list<string> the record numbers a header line links to */
function linkedRecords(string $record, string $field): array
{
    preg_match_all('/\[ADR-(\d{4})\]/', (string) recordHeader($record, $field), $matches);

    return $matches[1];
}

/**
 * @param  array<string, string>  $records
 * @return list<string> what breaks "replaced, never amended"
 */
function amendedRecords(array $records): array
{
    $findings = [];

    foreach ($records as $file => $record) {
        $number = substr($file, 0, 4);

        if (! in_array($number, RECORDS_WITH_HISTORY, true)
            && preg_match('/^#{2,}\s*(Amendments?|Addend(um|a)|Revisions?|Updates?|History)\b/mi', $record) === 1) {
            $findings[] = "$number has a section that amends it";
        }

        if (in_array($number, RECORDS_WITH_REVISIONS, true)) {
            continue;
        }

        foreach (['Amends', 'Amended by', 'Revises', 'Revised by'] as $field) {
            if (! in_array(recordHeader($record, $field), [null, 'none'], true)) {
                $findings[] = "$number names \"$field\"";
            }
        }

        if (preg_match('/revised|amended/i', (string) recordHeader($record, 'Date')) === 1) {
            $findings[] = "$number has a revised date";
        }
    }

    return $findings;
}

/**
 * @param  array<string, string>  $records
 * @return list<string> replacements that are not recorded on both records
 */
function oneSidedReplacements(array $records): array
{
    $byNumber = [];
    foreach ($records as $file => $record) {
        $byNumber[substr($file, 0, 4)] = $record;
    }

    $findings = [];

    foreach ($byNumber as $number => $record) {
        $number = sprintf('%04d', $number);
        $supersededBy = linkedRecords($record, 'Superseded by');
        $superseded = str_starts_with((string) recordHeader($record, 'Status'), 'superseded');

        if ($superseded !== ($supersededBy !== [])) {
            $findings[] = "$number: status and \"Superseded by\" disagree";
        }

        foreach (['Supersedes' => 'Superseded by', 'Superseded by' => 'Supersedes'] as $field => $counterpart) {
            foreach (linkedRecords($record, $field) as $other) {
                if (! in_array($number, linkedRecords($byNumber[$other] ?? '', $counterpart), true)) {
                    $findings[] = "$number: \"$field $other\" is missing as \"$counterpart\" on $other";
                }
            }
        }
    }

    return $findings;
}

/**
 * @param  array<string, string>  $records
 * @return list<string> where the registry and the files disagree (number, title, status)
 */
function registryMismatches(array $records, string $registry): array
{
    preg_match_all('/^\| \[(\d{4})\]\(([^)]+)\) \| (.+?) \| (.+?) \|[^|]*\|$/m', $registry, $rows, PREG_SET_ORDER);

    $findings = [];
    $listed = [];

    foreach ($rows as [, $number, $file, $title, $status]) {
        if (isset($listed[$file])) {
            $findings[] = "$number is listed twice";
        }
        $listed[$file] = true;

        $record = $records[$file] ?? null;
        if ($record === null || ! str_starts_with($file, "$number-")) {
            $findings[] = "$number: the row does not point to its record";

            continue;
        }

        preg_match('/^# ADR-(\d{4}): (.+)$/m', $record, $heading);
        if (($heading[1] ?? null) !== $number || trim($heading[2] ?? '') !== $title) {
            $findings[] = "$number: number or title differ from the record";
        }

        $recorded = explode(' ', (string) recordHeader($record, 'Status'))[0];
        $expected = [$recorded];
        foreach (linkedRecords($record, 'Superseded by') as $other) {
            $expected[] = "superseded by $other";
        }

        if (! in_array($status, $expected, true)) {
            $findings[] = "$number: status \"$status\" differs from the record";
        }
    }

    foreach (array_diff(array_keys($records), array_keys($listed)) as $file) {
        $findings[] = substr($file, 0, 4).' is not in the registry';
    }

    return $findings;
}

/** A small record for the counter-checks. */
function exampleRecord(string $number, string $status = 'accepted', string $supersedes = 'none', string $supersededBy = 'none'): string
{
    return "# ADR-$number: Example\n\n- **Status:** $status\n- **Date:** 2027-01-01\n"
        ."- **Supersedes:** $supersedes\n- **Superseded by:** $supersededBy\n\n## Decision\n";
}

it('amends no decision record', function () {
    expect(decisionRecords())->not->toBeEmpty()
        ->and(amendedRecords(decisionRecords()))->toBe([]);
});

it('records every replacement on both records', function () {
    expect(oneSidedReplacements(decisionRecords()))->toBe([]);
});

it('lists every record in the registry with its number, title and status', function () {
    expect(registryMismatches(decisionRecords(), decisionRegistry()))->toBe([]);
});

it('keeps no exception that no record needs', function () {
    $records = [];
    foreach (decisionRecords() as $file => $record) {
        $records[substr($file, 0, 4)] = $record;
    }

    foreach (RECORDS_WITH_HISTORY as $number) {
        expect($records[$number] ?? '')->toContain("\n## History\n");
    }

    foreach (RECORDS_WITH_REVISIONS as $number) {
        expect($records[$number] ?? '')->toMatch('/revised|\*\*(Revises|Revised by):\*\* \[/i');
    }
});

it('finds an amendment section, an amending relation and a revised date', function () {
    expect(amendedRecords(['0099-a.md' => exampleRecord('0099')]))->toBe([])
        ->and(amendedRecords(['0099-a.md' => exampleRecord('0099')."\n## Amendment 2027-02-01\n"]))
        ->toBe(['0099 has a section that amends it'])
        ->and(amendedRecords(['0099-a.md' => exampleRecord('0099')."- **Amends:** [ADR-0001](x.md)\n"]))
        ->toBe(['0099 names "Amends"'])
        ->and(amendedRecords(['0099-a.md' => str_replace('2027-01-01', '2027-01-01, revised 2027-02-01', exampleRecord('0099'))]))
        ->toBe(['0099 has a revised date']);
});

it('finds a replacement that one side lacks', function () {
    $new = exampleRecord('0099', supersedes: '[ADR-0098](b.md)');
    $old = exampleRecord('0098', 'superseded', supersededBy: '[ADR-0099](a.md)');

    expect(oneSidedReplacements(['0099-a.md' => $new, '0098-b.md' => $old]))->toBe([])
        ->and(oneSidedReplacements(['0099-a.md' => $new, '0098-b.md' => exampleRecord('0098')]))
        ->toBe(['0099: "Supersedes 0098" is missing as "Superseded by" on 0098'])
        ->and(oneSidedReplacements(['0099-a.md' => exampleRecord('0099'), '0098-b.md' => $old]))
        ->toBe(['0098: "Superseded by 0099" is missing as "Supersedes" on 0099'])
        ->and(oneSidedReplacements(['0099-a.md' => $new, '0098-b.md' => str_replace('** superseded', '** accepted', $old)]))
        ->toBe(['0098: status and "Superseded by" disagree']);
});

it('finds a registry that does not fit the records', function () {
    $records = ['0099-a.md' => exampleRecord('0099')];
    $row = '| [0099](0099-a.md) | Example | accepted | 2027-01-01 |';

    expect(registryMismatches($records, $row))->toBe([])
        ->and(registryMismatches($records, ''))->toBe(['0099 is not in the registry'])
        ->and(registryMismatches($records, str_replace('Example', 'Other', $row)))
        ->toBe(['0099: number or title differ from the record'])
        ->and(registryMismatches($records, str_replace('accepted', 'proposed', $row)))
        ->toBe(['0099: status "proposed" differs from the record'])
        ->and(registryMismatches($records, str_replace('[0099]', '[0097]', $row)))
        ->toBe(['0097: the row does not point to its record']);
});
