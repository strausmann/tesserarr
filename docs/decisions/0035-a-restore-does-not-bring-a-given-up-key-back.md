<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0035: A restore does not bring a given-up PGP key back

- **Status:** proposed
- **Date:** 2026-12-31
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0034](0034-a-restore-does-not-bring-access-back.md)

## Context

A restore brings back the PGP keys of the backup. A key removed or replaced since then may be one its owner gave up,
and mail would be encrypted to it again. ADR-0034 compares what decides who gets in; this adds what decides how mail
to an account is protected.

## Decision

1. A stored key of the backup stays only when the database in use holds the same key for the same account. Otherwise,
   also for an account removed since, it is taken out of the restored database and reported per account, with its
   fingerprint when one is noted. Until the account stores a key again, `mail.without_key` decides.
2. A key set up since the backup is reported; the newer key is not copied over.
3. When the database in use withholds mail without a key and the backup sends it, the restored database withholds it.

## Rejected alternatives

- Reporting only: mail goes to the old key before anybody reads the report.
- Copying the newer key over: the restore would write personal data of one database into another.

## Consequences

An account whose key changed since the backup has to store it again.

## Enforced by

`tests/Feature/Console/RestoreReconciliationTest.php`.

## Revisit when

A key is stored for something else than an account.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
