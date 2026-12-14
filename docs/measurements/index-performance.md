<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Folder index measurements

Measured on the synthetic tree of `tests/Performance/LargeTreeTest.php`: 5,201 folders including the root (one folder
with 3,000 subfolders, three small files in each folder), PostgreSQL 18 with `pg_trgm`, in a container on a shared
8-core machine. Commit `c66b1de`. Each figure is the **median of 3 runs**, run one after another. The load average
before the runs was 5.65 and 7.26 after them, so the machine was busy: read the numbers as an order of magnitude, not as
a benchmark. **Nothing gates on a time**; the tests gate on counts and on whether the indexes can serve the queries.
CI writes the figures of its own run to the job summary of "PHP — folder index on a large tree".

| Measurement | Run 1 | Run 2 | Run 3 | Median |
| --- | --- | --- | --- | --- |
| Full scan, reading only (s) | 2.193 | 2.341 | 2.082 | 2.193 |
| Full scan and write to the index (s) | 2.310 | 2.267 | 2.120 | 2.267 |
| Incremental scan of the unchanged tree and write (s) | 1.835 | 1.663 | 1.899 | 1.835 |
| `readdir` calls, full | 5,201 | 5,201 | 5,201 | 5,201 |
| `readdir` calls, incremental, unchanged tree | 0 | 0 | 0 | 0 |
| One page of 100 children of the 3,000-child folder (ms) | 7.06 | 6.77 | 9.92 | 7.06 |
| Search for a fragment of 3 characters (ms) | 14.34 | 13.10 | 23.15 | 14.34 |

What they say:

- The unchanged tree costs 5,201 `stat` calls and **no** `readdir` in an incremental run (the gate is: fewer than a
  tenth of the full run's calls).
- The incremental **write** is not much faster than the full one (1.8 s against 2.3 s). The scanner skips the reads, but
  the writer still upserts each folder row, which dominates on a local file system where `readdir` is cheap. The saving
  matters on network file systems, where each `readdir` is a round trip; it was not measured here.
- The page and search queries were run on the plan the test checks: with `enable_seqscan = off` the page query uses
  `folder_index_children_index`; the search uses `folder_index_name_trgm` once the composite index is out of its way.
  On a table this small the planner may prefer another plan without that setting, which is right for the table size.
