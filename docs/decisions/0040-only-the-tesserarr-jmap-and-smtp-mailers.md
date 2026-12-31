<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0040: Only the tesserarr, JMAP and SMTP mailers are supported

- **Status:** proposed
- **Date:** 2026-12-31
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0039](0039-key-checks-and-security-mails.md), [ADR-0041](0041-one-time-budget-per-smtp-delivery.md)

## Context

Mail carries recipients and recovery links. The framework offers more transports than the application can vouch for:
`failover` and `roundrobin` write the server's answer, which may name the recipient, into the log, `log` writes the
whole mail, and `sendmail` has no time limit.

## Decision

1. The mailers are `tesserarr`, `jmap` and `smtp`. `log` and `array` exist only with `APP_ENV` `local` or `testing`.
2. The other mailers are taken out of the configuration when the application boots.
3. Another `MAIL_MAILER`, or with `smtp` a `MAIL_URL` that does not mean SMTP, stops web requests, `tesserarr:start`,
   `tesserarr:migrate`, the scheduler and the queue worker; the start and the migration end with exit code 78. The
   message names the allowed values and never a value of the configuration.
4. An empty `MAIL_MAILER` means `tesserarr`.

## Rejected alternatives

- Removing the entries from `config/mail.php` only: the framework merges its own mailers back in.
- Keeping `failover` and filtering what it logs: the logging is inside the mail library.
- Saying it in the documentation only: a wrong value would still send, and log.

## Consequences

Who wanted `sendmail`, Amazon SES, Postmark or Resend has to send over SMTP. An installation with such a value stops
at the next upgrade until it is changed.

## Enforced by

`tests/Feature/Runtime/RequiredMailerTest.php`.

## Revisit when

Another transport is needed and can be held to the rules on logging and time.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34), pull request
  [#344](https://github.com/strausmann/tesserarr/pull/344)
