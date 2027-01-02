<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0060: The password limit of an account stays invisible, and its holder is told

- **Status:** accepted
- **Date:** 2026-12-01
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0024](0024-every-limited-route-names-its-counter.md),
  [ADR-0053](0053-e-mail-addresses-are-encrypted-and-kept-out-of-logs.md)

## Decision

1. Password sign-ins are limited per account over all its sign-in names: 5 a minute from one address, 20 failed ones an
   hour from anywhere.
2. Past the limit a sign-in answers like a wrong password, also with the right one, until the window has passed.
3. When the hourly limit is reached, the holder is told once per window by mail, and the audit log says so.
4. Only failed attempts fill the hourly limit.

## Context

A visible refusal for the account would differ between "this address belongs to this username" and "it does not".

## Rejected alternatives

- Answering with "too many attempts" for the account: it tells which address belongs to which account.

## Consequences

Somebody who guesses can keep the password sign-in of an account closed for the hour. The person is not told at the
form why the right password fails. Other ways to sign in are not affected.

## Enforced by

`tests/Feature/Auth/SignInPausedTest.php`, `tests/Concurrency/SignInThrottleTest.php`.

## Revisit when

A sign-in form can tell the holder apart from others.

## References

- `website/src/content/docs/using/sign-in-methods.md`
