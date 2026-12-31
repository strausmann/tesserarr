<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0039: One key check per account, and no security mail lost to it

- **Status:** proposed
- **Date:** 2026-12-31
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0028](0028-migrate-waits-and-starts-over-before-the-first-migration.md),
  [ADR-0030](0030-containing-an-account.md), [ADR-0040](0040-only-the-tesserarr-jmap-and-smtp-mailers.md),
  [ADR-0041](0041-one-time-budget-per-smtp-delivery.md)

## Context

Checking a public key takes seconds and one of a few slots. Without a bound per account, one person can take them all;
with a bound that also covers mail, a busy account would lose the mails that protect it.

## Decision

1. A signed-in account runs at most one key check of its requests at a time; a second one is refused at once.
2. A key is never checked inside a database transaction.
3. A check that could not be made says nothing about the key: a stored key is not treated as defective.
4. Sealing a mail takes a slot, not the account's place. The one exception is the test mail, which a person seals
   inside their own request.
5. A security mail (recovery notice, confirmation link, notice to the old address) is written to the queue in the
   transaction of its cause and judged by the worker. It never fails because an account's place is taken.
6. The queue is the database of the application. With another one the web container (also with the image's default
   command), `tesserarr:migrate`, the scheduler and the worker stop at start.
7. Every mail to an account ends with one entry in the audit log, written in one place for all mail classes: sent,
   withheld with the reason, given up with the reason, or withdrawn from the queue. A recovery invitation that fails
   has a second entry, about the invitation. A restore discards the waiting mail of the restored database as a whole
   and only counts it. A confirmation link that does not go out is also said on the account.
8. A mail to an account that a worker holds is not withdrawn from outside. The worker decides immediately before the
   handover to the transport whether it still holds (the account exists, the invitation behind its link is not revoked) and
   writes the entry. A mail without an account of its own (an invitation) is taken out of the queue at once and is never tried
   again; where a worker holds it, that worker writes the entry, and only if the mail did not go out. No mail that no longer holds is stored among the failed jobs.

## Rejected alternatives

- A cache of check results: a revoked or expired key would still pass.
- A second queue connection as an outbox: one more worker that can be missing unnoticed.
- The account's place for every sealing: anyone holding it could suppress the mails.

## Consequences

While a check of the account runs, an address change is not refused; the worker finds a key that cannot be used.
An address change can be accepted and its mails still not go out: the audit log and the account page say so.

## Enforced by

`tests/Feature/Privacy/KeyCheckTurnEmailTest.php`, `tests/Feature/Invitations/RecoveryNoticeQueueTest.php`,
`tests/Feature/Runtime/RequiredQueueTest.php`, `tests/Feature/Mail/AccountMailOutcomeTest.php`; the refusal inside a
transaction is in `App\Mail\KeyCheck`.

## Revisit when

Another queue has to be supported, or a key check becomes cheap enough to need no bound.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34), pull request
  [#339](https://github.com/strausmann/tesserarr/pull/339)
