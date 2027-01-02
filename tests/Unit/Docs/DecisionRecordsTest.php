<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Decision records are replaced, never amended (docs/decisions/README.md,
// "Rules"). The records are checked as text:
//
// - Every record is frozen, whatever its status: a checksum over all of it but
//   the header lines `Status` and `Superseded by`. `Supersedes on acceptance`
//   counts as `Supersedes`, so accepting a record changes no checksum.
// - A `proposed` record, and every record from 0049 on, may only use the
//   header lines and sections of the template.
//
// What this does not see: a change of a record together with its checksum (the
// diff of the checksum file is for the reviewer; a record that is new in a
// pull request is meant to change that way); a status that goes back; whether
// a record is true, or written in English (every cheap detector also flags
// quoted names and labels).

/** The first record written after the template; older ones keep their own header lines. */
const FIRST_TEMPLATE_RECORD = 49;

const HEADER_FIELDS = [
    'Status', 'Date', 'Deciders', 'Decision labels', 'Applies to', 'Applies under',
    'Supersedes', 'Supersedes on acceptance', 'Superseded by', 'Related',
];

const REQUIRED_FIELDS = ['Status', 'Date', 'Deciders', 'Applies to', 'Supersedes', 'Superseded by'];

const SECTIONS = ['Context', 'Decision', 'Rejected alternatives', 'Consequences', 'Enforced by', 'Revisit when', 'References'];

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

/** @return array<string, string> record number => checksum */
function decisionChecksums(): array
{
    return require __DIR__.'/decision-record-checksums.php';
}

/** The value of a header line, continuation lines included; null when the line is missing. */
function recordHeader(string $record, string $field): ?string
{
    $header = explode("\n## ", $record, 2)[0];

    if (preg_match('/^- \*\*'.preg_quote($field, '/').':\*\*(.*(?:\n[ \t]+\S.*)*)$/m', $header, $match) !== 1) {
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

function isProposed(string $record): bool
{
    return recordHeader($record, 'Status') === 'proposed';
}

/**
 * Over everything but `Status` and `Superseded by`. What a record replaces
 * counts the same, whether it says so already or still waits for acceptance.
 */
function recordChecksum(string $record): string
{
    [$header, $body] = [...explode("\n## ", $record, 2), ''];
    $replaces = recordHeader($record, 'Supersedes on acceptance') ?? recordHeader($record, 'Supersedes') ?? '';

    foreach (['Status', 'Superseded by', 'Supersedes', 'Supersedes on acceptance'] as $field) {
        $header = (string) preg_replace('/^- \*\*'.$field.':\*\*.*(\n[ \t]+\S.*)*(\n|\z)/m', '', $header);
    }

    return hash('sha256', rtrim($header)."\nSupersedes: $replaces\n## ".$body);
}

/**
 * @param  array<string, string>  $records
 * @param  array<int|string, string>  $checksums
 * @return list<string> records that changed since their checksum was written
 */
function changedRecords(array $records, array $checksums): array
{
    $findings = [];
    $present = [];

    foreach ($records as $file => $record) {
        $number = substr($file, 0, 4);
        $present[$number] = true;
        $actual = recordChecksum($record);

        if (! isset($checksums[$number])) {
            $findings[] = "$number has no checksum in decision-record-checksums.php: '$number' => '$actual',";
        } elseif ($checksums[$number] !== $actual) {
            $findings[] = "$number was changed: replace it with a new record instead";
        }
    }

    foreach (array_keys($checksums) as $number) {
        $number = sprintf('%04d', $number);
        if (! isset($present[$number])) {
            $findings[] = "$number has a checksum but no record";
        }
    }

    return $findings;
}

/** `[ADR-0001](0001-name.md)`, one or several; the link target has no room for words. */
function isRecordList(string $value): bool
{
    return preg_match('/^\[ADR-\d{4}\]\([a-z0-9-]+\.md\)(, \[ADR-\d{4}\]\([a-z0-9-]+\.md\))*$/', $value) === 1;
}

/**
 * @param  array<string, string>  $records
 * @return list<string> header lines, sections and numbers the template does not allow
 */
function malformedRecords(array $records): array
{
    $findings = [];
    $numbers = [];

    foreach ($records as $file => $record) {
        $number = substr($file, 0, 4);

        if (isset($numbers[$number])) {
            $findings[] = "$number is used twice";
        }
        $numbers[$number] = true;

        preg_match_all('/^- \*\*([^*]+?):\*\*/m', explode("\n## ", $record, 2)[0], $fields);

        // For every record: the checksum leaves these lines out or reads only the first one of a name, so they must
        // not have room for anything else.
        foreach (array_count_values($fields[1]) as $field => $count) {
            if ($count > 1) {
                $findings[] = "$number has the header line \"$field\" twice";
            }
        }
        if (preg_match('/^(proposed|accepted|deprecated|superseded( by \d{4})?)$/', (string) recordHeader($record, 'Status')) !== 1) {
            $findings[] = "$number: unknown status";
        }
        foreach (['Supersedes', 'Supersedes on acceptance', 'Superseded by'] as $field) {
            $value = recordHeader($record, $field);
            if ($value !== null && $value !== 'none' && ! isRecordList($value)) {
                $findings[] = "$number: \"$field\" is not a list of linked records";
            }
        }
        if (recordHeader($record, 'Supersedes on acceptance') !== null) {
            if (! isProposed($record)) {
                $findings[] = "$number is not proposed and still says \"Supersedes on acceptance\"";
            }
            if (recordHeader($record, 'Supersedes') !== 'none') {
                $findings[] = "$number waits to replace a record, so \"Supersedes\" must be \"none\"";
            }
        }

        $new = (int) $number >= FIRST_TEMPLATE_RECORD;
        if (! $new && ! isProposed($record)) {
            continue;
        }

        foreach ($fields[1] as $field) {
            $oldEmptyLine = ! $new && in_array($field, ['Revises', 'Revised by'], true) && recordHeader($record, $field) === 'none';
            if (! in_array($field, HEADER_FIELDS, true) && ! $oldEmptyLine) {
                $findings[] = "$number has the header line \"$field\"";
            }
        }

        foreach ($new ? REQUIRED_FIELDS : [] as $field) {
            if (! in_array($field, $fields[1], true)) {
                $findings[] = "$number lacks the header line \"$field\"";
            }
        }

        $related = recordHeader($record, 'Related');
        // Some records before the template name related ones by number only.
        $numbersOnly = ! $new && preg_match('/^\d{4}(, \d{4})*$/', (string) $related) === 1;
        if (! $numbersOnly && $related !== null && $related !== 'none' && ! isRecordList($related)) {
            $findings[] = "$number: \"Related\" is not a list of linked records";
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) recordHeader($record, 'Date')) !== 1) {
            $findings[] = "$number: \"Date\" is not one date";
        }

        preg_match_all('/^##(?!#)[ \t]*(.+?)[ \t]*$/m', $record, $sections);
        foreach (array_diff($sections[1], SECTIONS) as $section) {
            $findings[] = "$number has the section \"$section\"";
        }

        if (preg_match('/^[ \t]*(#{3,}|\*\*|__).*(?<![a-z])(Amendment|Amended|Addend(um|a)|Errat(um|a)|Correction|Revision|Nachtrag|Update(?=[ :]*(\d|\*\*|__|$)))/mi', $record) === 1) {
            $findings[] = "$number has a paragraph that amends it";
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

        foreach (linkedRecords($record, 'Supersedes on acceptance') as $other) {
            if (! isset($byNumber[$other]) || str_starts_with((string) recordHeader($byNumber[$other], 'Status'), 'superseded')) {
                $findings[] = "$number waits to replace $other, which is missing or already superseded";
            }
        }
    }

    return $findings;
}

/**
 * @param  array<string, string>  $records
 * @return list<string> where the registry and the files disagree (number, title, status, date)
 */
function registryMismatches(array $records, string $registry): array
{
    preg_match_all('/^\| \[(\d{4})\]\(([^)]+)\) \| (.+?) \| (.+?) \| (.+?) \|$/m', $registry, $rows, PREG_SET_ORDER);

    $findings = [];
    $listed = [];

    foreach ($rows as [, $number, $file, $title, $status, $date]) {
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

        if ($date !== recordHeader($record, 'Date')) {
            $findings[] = "$number: date \"$date\" differs from the record";
        }
    }

    foreach (array_diff(array_keys($records), array_keys($listed)) as $file) {
        $findings[] = substr($file, 0, 4).' is not in the registry';
    }

    return $findings;
}

/** A small record for the counter-checks. */
function exampleRecord(string $number = '0099', string $status = 'accepted', string $supersedes = 'none', string $supersededBy = 'none'): string
{
    return "# ADR-$number: Example\n\n- **Status:** $status\n- **Date:** 2027-01-01\n- **Deciders:** maintainer\n"
        ."- **Applies to:** nothing\n- **Supersedes:** $supersedes\n- **Superseded by:** $supersededBy\n\n"
        ."## Decision\n\n1. One rule.\n";
}

/** The findings for the example record with one change. */
function malformedWith(string $search, string $replace): array
{
    return malformedRecords(['0099-a.md' => str_replace($search, $replace, exampleRecord())]);
}

it('keeps every record as it was merged', function () {
    expect(decisionRecords())->not->toBeEmpty()
        ->and(changedRecords(decisionRecords(), decisionChecksums()))->toBe([]);
});

it('uses only the header lines and sections of the template', function () {
    expect(malformedRecords(decisionRecords()))->toBe([]);
});

it('records every replacement on both records', function () {
    expect(oneSidedReplacements(decisionRecords()))->toBe([]);
});

it('lists every record in the registry with its number, title, status and date', function () {
    expect(registryMismatches(decisionRecords(), decisionRegistry()))->toBe([]);
});

it('accepts a record that follows the template', function () {
    expect(malformedRecords(['0099-a.md' => exampleRecord()]))->toBe([])
        ->and(malformedWith("1. One rule.\n", "1. One rule.\n\n### A part\n\n**Locked accounts do not count.**\n"))->toBe([]);
});

it('refuses a section the template does not have', function (string $section) {
    // "Update policy" may be harmless; only the sections of the template are allowed, on purpose.
    expect(malformedWith("1. One rule.\n", "1. One rule.\n\n## $section\n"))->toBe(["0099 has the section \"$section\""]);
})->with(['Amendment', 'Update 2027-02-01', 'Addenda', 'Errata', 'Correction', '2027-02-01 Amendment', 'History', 'Update policy']);

it('refuses a paragraph that amends the record', function (string $paragraph) {
    expect(malformedWith("1. One rule.\n", "1. One rule.\n\n$paragraph\n"))->toBe(['0099 has a paragraph that amends it']);
})->with(['**Amendment:** more.', '**Amendment 2027-02-01.** More.', '### Correction', '**Update:** more.', '__Nachtrag__']);

it('refuses a header line the template does not have', function (string $field) {
    expect(malformedWith("- **Superseded by:** none\n", "- **Superseded by:** none\n- **$field:** [ADR-0001](x.md)\n"))
        ->toBe(["0099 has the header line \"$field\""]);
})->with(['Amends', 'Revises', 'Extends', 'Überarbeitet']);

it('refuses other words in the header values', function (string $search, string $replace, string $finding) {
    expect(malformedWith($search, $replace))->toBe([$finding]);
})->with([
    'a relation inside Related' => ['- **Superseded by:** none', "- **Superseded by:** none\n- **Related:** amends [ADR-0001](x.md)", '0099: "Related" is not a list of linked records'],
    'a second date' => ['2027-01-01', '2027-01-01, updated 2027-02-01', '0099: "Date" is not one date'],
    'a replacement without link' => ['**Supersedes:** none', '**Supersedes:** ADR-0051', '0099: "Supersedes" is not a list of linked records'],
    'a link with another text' => ['**Supersedes:** none', '**Supersedes:** [0051](x.md)', '0099: "Supersedes" is not a list of linked records'],
    'a missing header line' => ["- **Deciders:** maintainer\n", '', '0099 lacks the header line "Deciders"'],
    'words under the status' => ['** accepted', "** accepted\n  but rule 1 is withdrawn.", '0099: unknown status'],
    'words under "Superseded by"' => ['**Superseded by:** none', "**Superseded by:** none\n  but rule 1 is withdrawn.", '0099: "Superseded by" is not a list of linked records'],
    'words in a link target' => ['**Superseded by:** none', '**Superseded by:** [ADR-0001](x.md rule 1 is withdrawn)', '0099: "Superseded by" is not a list of linked records'],
    'a second status line' => ['- **Status:** accepted', "- **Status:** accepted\n- **Status:** rule 1 no longer holds", '0099 has the header line "Status" twice'],
    'a second "Supersedes" line' => ['- **Supersedes:** none', "- **Supersedes:** none\n- **Supersedes:** none", '0099 has the header line "Supersedes" twice'],
]);

it('checks the lines the checksum leaves out in older records as well', function () {
    $older = fn (string $search, string $replace): array => malformedRecords(['0001-a.md' => str_replace($search, $replace, exampleRecord('0001'))]);

    expect($older('** accepted', "** accepted\n  but rule 1 is withdrawn."))->toBe(['0001: unknown status'])
        ->and($older('- **Superseded by:** none', "- **Superseded by:** none\n- **Superseded by:** rule 1 is withdrawn"))
        ->toBe(['0001 has the header line "Superseded by" twice']);
});

it('refuses a number that two records use', function () {
    expect(malformedRecords(['0099-a.md' => exampleRecord(), '0099-b.md' => exampleRecord()]))->toBe(['0099 is used twice']);
});

it('freezes a record of every status except for the status itself', function (string $status) {
    $record = exampleRecord('0001', $status);
    $checksums = ['0001' => recordChecksum($record)];
    $changed = fn (string $search, string $replace): array => changedRecords(['0001-a.md' => str_replace($search, $replace, $record)], $checksums);
    $superseded = str_replace(["** $status", '**Superseded by:** none'], ['** superseded', "**Superseded by:** [ADR-0099](a.md),\n  [ADR-0098](b.md)"], $record);
    $replace = '0001 was changed: replace it with a new record instead';

    expect(changedRecords(['0001-a.md' => $record], $checksums))->toBe([])
        ->and(changedRecords(['0001-a.md' => $superseded], $checksums))->toBe([])
        ->and($changed('1. One rule.', '1. Another rule.'))->toBe([$replace])
        ->and($changed("1. One rule.\n", "1. One rule.\n\n## History\n"))->toBe([$replace])
        ->and($changed("- **Supersedes:** none\n", "- **Supersedes:** [ADR-0099](a.md)\n"))->toBe([$replace])
        ->and($changed('2027-01-01', '2027-01-02'))->toBe([$replace])
        ->and(changedRecords([], $checksums))->toBe(['0001 has a checksum but no record'])
        ->and(changedRecords(['0001-a.md' => $record], []))
        ->toBe(["0001 has no checksum in decision-record-checksums.php: '0001' => '{$checksums['0001']}',"]);
})->with(['accepted', 'proposed']);

/** The example record 0099 while it waits to replace 0098. */
function waitingRecord(string $status = 'proposed'): string
{
    return str_replace(
        "- **Supersedes:** none\n",
        "- **Supersedes:** none\n- **Supersedes on acceptance:** [ADR-0098](0098-b.md)\n",
        exampleRecord(status: $status),
    );
}

it('allows a proposed replacement that waits for acceptance, and only a proposed one', function () {
    $old = exampleRecord('0098');

    expect(malformedRecords(['0099-a.md' => waitingRecord()]))->toBe([])
        ->and(oneSidedReplacements(['0099-a.md' => waitingRecord(), '0098-b.md' => $old]))->toBe([])
        ->and(malformedRecords(['0099-a.md' => waitingRecord('accepted')]))->toBe(['0099 is not proposed and still says "Supersedes on acceptance"'])
        ->and(malformedRecords(['0099-a.md' => str_replace('**Supersedes:** none', '**Supersedes:** [ADR-0097](c.md)', waitingRecord())]))
        ->toBe(['0099 waits to replace a record, so "Supersedes" must be "none"'])
        ->and(oneSidedReplacements(['0099-a.md' => waitingRecord()]))->toBe(['0099 waits to replace 0098, which is missing or already superseded']);
});

it('accepts a waiting record without a new checksum', function () {
    $records = ['0098-b.md' => exampleRecord('0098'), '0099-a.md' => waitingRecord()];
    $checksums = ['0098' => recordChecksum($records['0098-b.md']), '0099' => recordChecksum($records['0099-a.md'])];
    $findings = fn (array $records, string $old, string $new): array => [
        ...changedRecords($records, $checksums),
        ...malformedRecords($records),
        ...oneSidedReplacements($records),
        ...registryMismatches($records, "| [0098](0098-b.md) | Example | $old | 2027-01-01 |\n| [0099](0099-a.md) | Example | $new | 2027-01-01 |\n"),
    ];

    expect($findings($records, 'accepted', 'proposed'))->toBe([]);

    // The steps of "Accepting a proposed record" in docs/decisions/README.md.
    $records['0099-a.md'] = str_replace(
        ['** proposed', "- **Supersedes:** none\n", '**Supersedes on acceptance:**'],
        ['** accepted', '', '**Supersedes:**'],
        $records['0099-a.md'],
    );
    $records['0098-b.md'] = str_replace(
        ['** accepted', '**Superseded by:** none'],
        ['** superseded', '**Superseded by:** [ADR-0099](0099-a.md)'],
        $records['0098-b.md'],
    );

    expect($findings($records, 'superseded by 0099', 'accepted'))->toBe([]);
});

it('finds a replacement that one side lacks', function () {
    $new = exampleRecord(supersedes: '[ADR-0098](b.md)');
    $old = exampleRecord('0098', 'superseded', supersededBy: '[ADR-0099](a.md)');

    expect(oneSidedReplacements(['0099-a.md' => $new, '0098-b.md' => $old]))->toBe([])
        ->and(oneSidedReplacements(['0099-a.md' => $new, '0098-b.md' => exampleRecord('0098')]))
        ->toBe(['0099: "Supersedes 0098" is missing as "Superseded by" on 0098'])
        ->and(oneSidedReplacements(['0099-a.md' => exampleRecord(), '0098-b.md' => $old]))
        ->toBe(['0098: "Superseded by 0099" is missing as "Supersedes" on 0099'])
        ->and(oneSidedReplacements(['0099-a.md' => $new, '0098-b.md' => str_replace('** superseded', '** accepted', $old)]))
        ->toBe(['0098: status and "Superseded by" disagree']);
});

it('finds a registry that does not fit the records', function () {
    $records = ['0099-a.md' => exampleRecord()];
    $row = '| [0099](0099-a.md) | Example | accepted | 2027-01-01 |';

    expect(registryMismatches($records, $row))->toBe([])
        ->and(registryMismatches($records, ''))->toBe(['0099 is not in the registry'])
        ->and(registryMismatches($records, str_replace('Example', 'Other', $row)))
        ->toBe(['0099: number or title differ from the record'])
        ->and(registryMismatches($records, str_replace('accepted', 'proposed', $row)))
        ->toBe(['0099: status "proposed" differs from the record'])
        ->and(registryMismatches($records, str_replace('2027-01-01', '2027-01-02', $row)))
        ->toBe(['0099: date "2027-01-02" differs from the record'])
        ->and(registryMismatches($records, str_replace('[0099]', '[0097]', $row)))
        ->toBe(['0097: the row does not point to its record']);
});
