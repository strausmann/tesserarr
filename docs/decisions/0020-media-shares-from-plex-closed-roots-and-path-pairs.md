<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0020: Media shares from Plex libraries, closed roots and path pairs

- **Status:** accepted
- **Date:** 2026-12-15
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0016](0016-single-authorization-function.md), [ADR-0018](0018-external-address-and-plex-web-links.md)

## Context

A media share is a root folder on this server. Plex already knows the folders, but under the paths Plex sees. Taking
them over must not let an operator (or a bug) expose system folders or Tesserarr's own data, and must not need typing
the same translation for every library.

## Decision

1. One page, `/media-shares/new`, offers the Plex libraries of every answering server and the form by hand. Both use the
   same rules (`MediaShareRootRules`) and the same writer (`MediaShareWriter`), under the lock `media_shares.root`.
2. A root is refused when it equals, lies below or above a closed folder (`ForbiddenRoots`: system folders, application,
   storage, database, backup and writable paths), compared on the real path and on segment boundaries. Optional
   `TESSERARR_SHARE_ROOTS` allows only listed folders; a list without a valid entry allows nothing.
3. One real folder is the root of one central share (checked under the lock, barrier `media-share.root-check`).
   Overlap stays allowed and is marked. An existing share on a now closed path stays and is marked.
4. The translation of a Plex path into a local one happens on the server only: a readable identical path first, then the
   longest stored prefix pair (`plex_import_prefixes`, at most 32 per connection), then nothing. Nothing is ticked
   on its own; the server checks every row again on create (at most 50 rows, one transaction).
5. `media_shares.plex_connection_id` and `plex_section_key` record the origin; a CHECK allows a connection only with a
   key. They are set by the importer, never by a request field.
6. Permission is `shares.manage` only. Audit: `media_share.create` (source, connection slug), `plex_import_prefix.set`,
   `plex_import_prefix.remove`; the context never holds a path.

## Rejected alternatives

- Browser-side translation: it would send Plex paths to people who may not see them and skip the server's checks.
- Pre-ticked rows: one wrong click would expose a folder.
- A deny list of text prefixes: a symbolic link or a sibling with the same start would pass.

## Consequences

The states of a row are a directory oracle, accepted: a person with `shares.manage` learns from `forbidden_root` or
`outside_allowed_roots` (versus `unreadable`) whether a folder exists outside the allowed roots or on a closed path.
The same person can already create a share on any folder that is not closed, and a share lists what is below it, so
the states add nothing they could not reach. A refusal never repeats the path or the answer of the file system.

The closed list covers `/var/backups`, `/var/cache`, `/var/spool` and the data folders of the web server
(`/data/caddy`, `/config/caddy`); since a folder above a closed one is closed as well, `/data` and `/config` cannot be
shares either. An import row names a library the server lists at that moment as its origin, else it is refused.

Old shares on closed paths are marked, not removed. The check on create can still refuse a row the preview called
readable; the page then shows the server's state for that row.

## Enforced by

`ForbiddenRootsTest`, `ManualShareRulesTest`, `PlexShareImportTest`, `PlexShareProposalsTest`, `PlexPathTranslatorTest`,
`RouteInventoryTest`.

## Revisit when

A second integration needs the same take-over, or the closed list must be configurable.

## References

Task 22b, issue 254.
