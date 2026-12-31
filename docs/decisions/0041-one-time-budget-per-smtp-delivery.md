<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0041: One time budget and a bounded answer for each SMTP delivery

- **Status:** proposed
- **Date:** 2026-12-31
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0039](0039-key-checks-and-security-mails.md), [ADR-0040](0040-only-the-tesserarr-jmap-and-smtp-mailers.md)

## Context

The mail library limits each read, not the delivery. A server that answers byte by byte held a queue worker past its
job limit, and a test mail held a web thread past `max_execution_time`. It also limits no answer: an endless one
ends the process for lack of memory.

## Decision

1. An SMTP delivery has one deadline for connecting, TLS, every command and the message: 45 seconds in the queue
   (the job has 60), 15 seconds where a person waits for the page. A reconnect inside one delivery keeps the deadline.
2. This holds for the SMTP account of the settings page and for `MAIL_MAILER=smtp`. The test mail over JMAP has the
   same 15 seconds.
3. A delivery given up for time has the reason `smtp_timeout` and counts as outcome unknown: the server may have taken
   the mail. The queue tries again as after any stopped delivery.
4. The lookup of the server's name is not part of the budget; the resolver of the host limits it.
5. An answer line is read up to 4 KiB (RFC 5321 allows 512 bytes), all answers of one delivery up to 64 KiB. Beyond
   that the delivery is given up with the reason `smtp_answer_too_large`, treated like `smtp_timeout`.

## Rejected alternatives

- A shorter timeout per read: a server that sends one byte in time never reaches it.
- Ending the worker with the default action of `SIGALRM`: no help for a web request, and the worker ends without
  tidying up.

## Consequences

The application brings its own SMTP stream in place of the library's, so changes of the library's stream have to be
looked at. A very slow server that answered before may now be given up, and a mail may arrive twice.

## Enforced by

`tests/Feature/Mail/SmtpDeadlineTest.php`, `tests/Feature/Mail/MailSettingsTest.php`,
`tests/Feature/Mail/AccountMailOutcomeTest.php`, `tests/Feature/SelfTest/SelfTestCommandTest.php`.

## Revisit when

The mail library offers a deadline for a whole delivery, or the job limit of the queue changes.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34), pull request
  [#344](https://github.com/strausmann/tesserarr/pull/344)
