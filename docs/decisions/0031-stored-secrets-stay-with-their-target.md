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
   encryption; OIDC: issuer; mail sign-in: the discovery the page shows; a connection: scheme, host, port and path).
   Otherwise it is asked for again.
2. A client of an outside service limits the size of the answer, takes no compressed one, uses no proxy from the
   environment and refuses the address ranges of one shared list (`AddressRanges`).
3. A secret on a satellite goes to the configured address including its path.
4. Of a PGP key, own code checks only the shape (size, number of packets, no compressed or encrypted packet, one
   public key) and changes nothing. Whether it is valid, revoked or expired the library decides. Everything it does
   with the key, the encryption included, runs in a process with a limit of time and memory: a probe is encrypted
   when the key is stored, and each mail is checked and encrypted there. That process inherits no secret, and only
   a few run at once. Work that does not end says nothing about the key: a key handed in is refused, a mail is tried
   again a few times; nothing goes out unencrypted. What a page shows of a key is noted (encrypted) when it is
   stored, or later by the scheduler; a migration reads no key.

## Rejected alternatives

- Dropping the stored secret on every change of the settings: changes of unrelated fields would need it again.
- Judging algorithms, parameter sizes and signatures of a key in own code: a second reading of OpenPGP, which lost
  meaning the library keeps (the expiry of a revoked user id) and left expensive kinds open.
- A second confirmation for looking up a mail server: the lookup sends no secret and changes no working account.

## Consequences

A satellite behind a reverse proxy path has to name that path in `TESSERARR_SATELLITE_SYNCTHING_URL`.

## Enforced by

`tests/Feature/Mail/SecretBindingTest.php`, `tests/Feature/Connections/HostileAnswerTest.php`,
`tests/Unit/Connections/AddressRangesTest.php`, `tests/Unit/Satellites/SyncthingCheckTest.php`,
`tests/Unit/Mail/PublicKeyPacketsTest.php`, `tests/Feature/Mail/KeyCheckBoundsTest.php`.

## Revisit when

A new client of an outside service or a new stored secret is added.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
