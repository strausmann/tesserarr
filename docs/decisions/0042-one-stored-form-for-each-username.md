<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0042: One stored form for each username

- **Status:** proposed
- **Date:** 2027-01-01
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0015](0015-login-methods-and-upstream-mfa-trust.md)

## Context

The username is a sign-in name. Some writings allow two ways to type what looks the same, and Unicode lists which one
not to write (`DoNotEmit.txt`). Both as usernames would be two names nobody can tell apart; refusing one would refuse
common spellings that keyboards produce.

## Decision

1. Each username has one stored form: lower case, NFC, and every listed sequence written the way it stands for. The
   same form is used wherever a username comes in.
2. What has no form a username can carry is refused. So are two dependent vowel signs on one Khmer consonant.
3. A name stored before keeps its form. It is looked up as typed first and in the written form second; uniqueness
   compares the written forms.
4. A length limit comes before every normalisation or rewrite; a longer text stays as it is and is refused by its
   length. Rewriting stops at 512 bytes.

## Rejected alternatives

- Refusing the other spelling: a person cannot see what is wrong with a name that looks right.
- Migrating stored names: collisions would mean changing somebody's sign-in name without asking.

## Consequences

A stored name can differ in code points from what was typed, and looks nearly the same. An old name is found only as
it is stored. The list follows one Unicode version and matches literally.

## Enforced by

`tests/Feature/Identity/UsernameSpellingTest.php`, `tests/Feature/Identity/DoNotEmitTableTest.php`,
`tests/Feature/Identity/NameCostTest.php`.

## Revisit when

The list of a newer Unicode version is taken over, or accounts with old forms are to be renamed.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34), pull request
  [#348](https://github.com/strausmann/tesserarr/pull/348)
