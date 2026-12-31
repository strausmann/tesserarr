<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0037: A recovery switches off the other ways to sign in

- **Status:** proposed
- **Date:** 2026-12-31
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0029](0029-an-own-second-factor-is-asked-for-at-every-sign-in.md),
  [ADR-0030](0030-containing-an-account.md)

## Decision

1. A redeemed recovery link switches off every way to sign in except the one it set up or was used with: passkeys as a
   sign-in of their own, linked sign-ins (OIDC, Plex, header) and the password. Nothing is deleted.
2. It does so at once when the account has no second factor or the redemption proves it (ADR-0029). Otherwise the new
   way is noted on the account, and the others are switched off the moment a session signed in with exactly that way
   (never by "remember me") has proven the factor; where the account has no factor left by then (an operator reset
   it), the next sign-in with that way does it without one. Every other session and API access ends then; the session
   that proved it keeps its id and, where the person chose it, its "remember me". A second redemption replaces the
   note; it lapses when the noted way is removed or replaced, or when the holder answers for it (8).
3. Every sign-in asks one place (`App\Identity\DisabledSignIns`), and every session is made in one place
   (`App\Identity\SignInGate`), under the lock of the account: a way switched off, sign-ins ended, a new password or
   a lock that happened since the way was checked refuse it. The one exception is "remember me", which the guard
   recalls by itself: its token and the sign-in number come from the same row, every ending of sign-ins removes the
   token and raises the number, and a recalled session proves no factor. A switched-off password counts as no password
   everywhere. Second factors stay: a passkey still confirms and still is the second step.
4. The holder allows a way again or removes it, with a fresh confirmation; an account without a second factor confirms
   as it would to set up its first one. Removing deletes the block with the entry: where automatic linking is on, the
   same provider account can be linked again. Leaving it switched off prevents that.
5. Where the last way in is protected, a switched-off way is none, and the new way of a waiting note counts only when
   the account has no other way that is not switched off.

6. A restore never switches a way on again: switched off today or in the backup stays off, also where it was allowed
   again since (reported). Where ways were switched off after the backup was taken, a way of the backup the account no
   longer has today is switched off too. A waiting note is taken over where the backup holds its way. An account left
   without a way is reported, not opened (ADR-0034).

7. Every use of a recovery link is mailed to the address confirmed before it, sealed to the key of before, with the
   time and the new way and without a link; also where the switching off still waits. The job is written in the
   transaction of the redemption (ADR-0039) and no change of the address withdraws it. The account page of the
   operator says when a link was used, for as long as the audit log keeps the entry (ADR-0021).

8. While a note waits, the holder answers for it, each time with a fresh confirmation by a passkey or the
   authenticator app. "That was not me" removes the noted way and the note, ends every other session, API access and
   open link, and is logged; it is refused where the account would be left without a way to sign in. The confirmed
   address of the account is mailed which new way was thrown away and when, without a link, under the rules of 7.
   There is no answer "that was me": a session that signed in with the noted way settles the note by itself once it
   has proven the factor (2). An account without a factor has no answer here; it signs in with the new way or asks the
   operator.
9. While a note waits, the holder cannot remove the last second factor, and cannot change or remove the PGP key or the
   address of the account (nor send a waiting address its link again): whoever holds the noted way has not shown to be
   the holder, and the mails of 7 and 8 must stay readable where they were. The redemption itself ends an address change
   begun before it (ADR-0030). An operator's reset stays as in 2, and an operator changes the address of others as
   before. The authenticator app is never removed where no way to sign in would be left without it.
10. A redemption is taken only where the sign-in that follows it would be: an identity that needs an own factor the
    account does not have, or a sign-in method switched off by then, uses nothing up and changes nothing. Such an
    identity is no way in where the last one is protected. An account that had no way in before a sign-in method is
    switched off does not stop the switching off. A password or passkey way switched off after the link was reserved
    ends the reservation, so that the link opens again at once.
11. Removing a passkey or the authenticator app replaces the remember token of the account, with or without a
    password: a device that had "remember me" does not stay signed in by the cookie alone. The browser that removes
    keeps its own, where it had one; open sessions stay.

## Context

A recovery takes an account back (ADR-0030), but it cannot tell a lost phone from a passkey somebody else added. A list
of entries to review, answered only by "the right" sessions, had to judge every change any session makes and was not
kept tight.

## Rejected alternatives

- Removing the other ways: the person loses working ways in without being asked.
- Switching off at once in every case: a stolen link without the factor gets no session but locks the holder out.
- Asking for the factor inside the redemption: new steps in every way of redeeming, including the returns from providers.
- Leaving the ways on and listing them: see Context.

## Consequences

- **A stolen link plus a new passkey gives a full session and switches the holder's ways off**, also where the account
  has an authenticator app, because a new passkey proves the factor (ADR-0029). Against it: the holder is mailed
  when the link is issued (ADR-0030) and when it is used (both only where an address is confirmed), the link is valid
  for a short time, and an operator can issue a new link.
- A stolen link without the factor switches nothing off. A password it sets still replaces the old one, as before
  (ADR-0030); the holder's passkeys and linked sign-ins keep working.
- A factor that somebody else added before the recovery, together with a way to sign in of their own, can answer "That
  was not me" against the new way, again after every new link. A new link brings the holder back only with a new passkey
  set up through it, which proves a factor and switches the other ways off at once, or after the operator has reset the
  factors first. The answer is logged, and the operator's page of the account shows when it was given.
- Because the session keeps its id, a copy of that one session cookie stays signed in through the switching off.
  The note that keeps it holds only with the audit entry of that change, so a change that is rolled back keeps none.
- Somebody whose only new way is switched off later by an operator needs a new recovery link.
- A new way to sign in must ask `DisabledSignIns` and start its session through `SignInGate`.

## Enforced by

`tests/Feature/Accounts/DisabledSignInsTest.php`, `tests/Feature/Security/SignInGateTest.php`,
`tests/Concurrency/SignInGateLockTest.php`, `tests/Concurrency/RecoveryAnswerRaceTest.php`,
`tests/Feature/Invitations/RecoveryUsedMailTest.php`, `tests/Feature/Invitations/RedeemMethodOffTest.php`,
`tests/Feature/Mfa/KeptSessionTest.php`,
`resources/js/components/account/RecoveryNotice.test.ts`.

## Revisit when

A sign-in method is added, or the invitation flow learns to ask for the second factor itself.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
