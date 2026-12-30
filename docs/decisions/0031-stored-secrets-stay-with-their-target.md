<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0031: A stored secret stays with its target, and every answer from outside is limited

- **Status:** proposed
- **Date:** 2026-12-30
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0017](0017-satellite-connection-details-and-address-lock.md), [ADR-0020](0020-media-shares-from-plex-closed-roots-and-path-pairs.md)

## Context

Settings forms keep a stored secret when its field is left empty, while the address beside it can change. Clients of
outside services differed in what they accepted as an answer.

## Decision

1. A stored secret is used only for the target it was entered for (SMTP: host, port, user name and no weaker
   encryption; OIDC: issuer; mail sign-in: the discovery the page shows). Otherwise it is asked for again.
2. A client of an outside service limits the size of the answer, takes no compressed one, uses no proxy from the
   environment and refuses the address ranges of one shared list (`AddressRanges`).
3. A secret on a satellite goes to the configured address including its path.
4. A PGP key is judged by its packets before the library reads it (algorithms, parameter sizes, number of keys and
   of signatures of its own); the library gets no revocation and no certification of others (`PublicKeyPackets`).

## Rejected alternatives

- Dropping the stored secret on every change of the settings: changes of unrelated fields would need it again.
- A second confirmation for looking up a mail server: the lookup sends no secret and changes no working account.

## Consequences

A satellite behind a reverse proxy path has to name that path in `TESSERARR_SATELLITE_SYNCTHING_URL`.

## Enforced by

`tests/Feature/Mail/SecretBindingTest.php`, `tests/Feature/Connections/HostileAnswerTest.php`,
`tests/Unit/Connections/AddressRangesTest.php`, `tests/Unit/Satellites/SyncthingCheckTest.php`,
`tests/Unit/Mail/PublicKeyPacketsTest.php`.

## Revisit when

A new client of an outside service or a new stored secret is added.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
