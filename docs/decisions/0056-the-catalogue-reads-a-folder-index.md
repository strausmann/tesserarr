<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0056: The catalogue reads a folder index, never the whole tree

- **Status:** accepted
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** `app/Indexing/`, satellite scans, catalogue views
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0013](0013-satellite-pull-model.md), [ADR-0055](0055-grants-by-folder-checked-in-one-place.md)

## Decision

1. The central instance keeps an index of folders, filled by a scan where the files are: path, size, change time and
   number of entries. No file names and no file contents. Scans run on a schedule; an incremental one reads only
   folders that changed.
2. The main view of the grants is the list of grant rules.
3. Folders are found by a search over the whole share and by a browser that shows one level at a time.
4. The browser pages, counts, filters and jumps from A to Z, and acts on several selected folders at once.
5. No view loads the whole tree.

## Context

Real shares have hundreds of folders at one level, and single folders with more than 3,000 below them.

## Rejected alternatives

- A tree of the whole share: too large for real collections.

## Consequences

The catalogue shows the state of the last scan. The new size of a file overwritten in place appears only with the next
full scan.

## Enforced by

`tests/Feature/Indexing/` and `tests/Unit/Indexing/`. `tests/Performance/LargeTreeTest.php` measures in a job of its own
that is not a required check.

## Revisit when

The catalogue needs titles instead of folders.

## References

- `website/src/content/docs/admin/media-shares-and-grants.md`
