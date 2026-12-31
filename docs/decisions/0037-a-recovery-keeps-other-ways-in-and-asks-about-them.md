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

1. A redeemed recovery link removes no passkey, authenticator app, linked sign-in, password, recovery code, confirmed
   address or PGP key that was there before.
2. The account page lists those (name, since when, last use where recorded), each with the way to remove or change it,
   until the list is empty or the account says it knows all. Of the password only the time of its last change is noted.
3. While the list is not empty, answering it and removing or changing a way in, the address or the PGP key need a
   session signed in with what the recovery set up, and a fresh confirmation with such a factor (the new password, only
   for an account without any second factor). A factor set up or a password changed by such a session counts too;
   "remember me" and older ways never do.
4. A password is removed only while another way to sign in stays.
5. Whoever issues a recovery link is told how many such entries the account has.

## Context

A recovery takes an account back (ADR-0030), but it cannot tell a lost phone from a passkey somebody else added. Removing
everything would take away ways in that the person still needs.

## Rejected alternatives

- Removing every passkey, app and link at the recovery: the person loses working ways in without being asked.
- Telling only the operator: they cannot know which entry is the person's own.
- Letting any signed-in session answer: somebody who still gets in with an old way would clear the list.

## Consequences

Until the account answers, a way in somebody else added still works, and mail still goes to the address and key that
were stored; whoever uses it can neither answer nor remove the holder's new way. Where what the recovery set up is gone,
a new recovery link starts over. A new way to sign in or to be reached that can survive a recovery must join the list
(`App\Accounts\SignInReview`).

## Enforced by

`tests/Feature/Accounts/SignInReviewTest.php`, `resources/js/components/account/SignInReview.test.ts`.

## Revisit when

A sign-in method is added whose entries the account page cannot remove.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
