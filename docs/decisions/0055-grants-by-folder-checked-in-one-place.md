<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0055: Grants name a folder at any depth and are checked in one place

- **Status:** proposed
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** media shares and grants (`app/Catalog/`)
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0016](0016-single-authorization-function.md),
  [ADR-0056](0056-the-catalogue-reads-a-folder-index.md)

## Decision

1. A grant names a media share and a folder in it, at any depth, not a whole library only.
2. A grant holds for everybody (the default) or for one account.
3. A folder is covered when it is the granted path or lies below it, compared by path segments.
4. One class, `GrantGate`, answers which folders an account may see; every route that reads folders goes through it.
5. Paths are resolved to their real location; what leads out of the share is refused.

## Context

Friends are to get parts of a collection, not all of a library. A second place that decides visibility would sooner or
later disagree with the first.

## Rejected alternatives

- Grants for whole libraries only: too coarse.

## Consequences

Totals, paging and search have to be restricted by the same rules, so the rules exist as SQL and as a reference in PHP
that tests hold to each other.

## Enforced by

`tests/Feature/Catalog/GrantGateCallersTest.php`, `tests/Feature/Catalog/GrantGateHttpTest.php`,
`tests/Unit/Catalog/GrantGateTest.php`.

## Revisit when

Grants have to name something else than a folder, for example a title.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
- `website/src/content/docs/admin/media-shares-and-grants.md`
