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
2. The account keeps the list of what is its own: what the redemption set up, and what a session entitled by rule 3 set
   up or changed since. **Everything else it has now** (passkeys, authenticator app, linked sign-ins, password, recovery
   codes, confirmed address, PGP key, API tokens), whenever it came, is listed on the account page with the way to
   remove or change it, until the list is answered. A thing is named by an id, a time or a hash; of the password only
   the time of its last change.
3. Entitled is a session that signed in with exactly one own way (that passkey, that linked identity, the own
   password), never by "remember me". While the review is open, only such a session may answer it, or replace or remove
   anything the account has. Answering takes a fresh confirmation with an own factor (the own password only for an
   account without any second factor).
4. Setting up what the account does not have yet stays possible for any signed-in session, so that a required second
   factor can always be set up; from a session that is not entitled it is listed.
5. A password is removed only while another way to sign in stays.
6. Whoever issues a recovery link is told how many such entries the account has.

## Context

A recovery takes an account back (ADR-0030), but it cannot tell a lost phone from a passkey somebody else added. Removing
everything would take away ways in that the person still needs.

## Rejected alternatives

- Removing every passkey, app and link at the recovery: the person loses working ways in without being asked.
- Telling only the operator: they cannot know which entry is the person's own.
- Letting any signed-in session answer: somebody who still gets in with an old way would clear the list.
- Listing what was noted at the recovery: what such a session adds or replaces afterwards would not show.
- Switching the old ways off at the recovery until the holder allows each again: the person loses working ways in
  without being asked, and every way needs a disabled state of its own.

## Consequences

Until the account answers, a way in somebody else added still works, and mail still goes to the address and key that
were stored; whoever uses it can neither answer nor replace or remove anything, and what they add is listed. Where the
own ways are gone, a new recovery link starts over. A new way to sign in or to be reached must join the list
(`App\Accounts\SignInReview`).

## Enforced by

`tests/Feature/Accounts/SignInReviewTest.php`, `SignInReviewMatrixTest.php` beside it, `resources/js/components/account/SignInReview.test.ts`.

## Revisit when

A sign-in method is added whose entries the account page cannot remove.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
