<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0037: A recovery keeps the other ways into an account and asks the account about them

- **Status:** proposed
- **Date:** 2026-12-31
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0030](0030-containing-an-account.md)

## Decision

1. A redeemed recovery link removes no passkey, no authenticator app, no linked sign-in, no confirmed address and no PGP
   key.
2. The account page lists those that existed before the recovery (name, since when, last used where recorded), each with
   the way to remove it (the address: to change it) behind the same confirmation as in its own section, until the list is
   empty or the account says it knows all.
3. Whoever issues a recovery link is told how many such entries the account has.

## Context

A recovery takes an account back (ADR-0030), but it cannot tell a lost phone from a passkey somebody else added. Removing
everything would take away ways in that the person still needs.

## Rejected alternatives

- Removing every passkey, app and link at the recovery: the person loses working ways in without being asked.
- Telling only the operator: they cannot know which entry is the person's own.

## Consequences

Until the account answers, a way in somebody else added still works, and mail still goes to the address and key that
were stored. A new way to sign in or to be reached that can survive a recovery must join the list
(`App\Accounts\SignInReview`).

## Enforced by

`tests/Feature/Accounts/SignInReviewTest.php`, `resources/js/components/account/SignInReview.test.ts`.

## Revisit when

A sign-in method is added whose entries the account page cannot remove.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
