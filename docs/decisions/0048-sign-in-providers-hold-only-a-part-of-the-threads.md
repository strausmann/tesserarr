<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0048: Requests to sign-in providers hold only a part of the PHP threads

- **Status:** proposed
- **Date:** 2027-01-01
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0046](0046-php-gets-only-complete-requests.md)

## Decision

1. Every request to an OIDC provider or to plex.tv takes a place of that provider (host and port) and one of all
   providers before it is sent, through the one HTTP client of these requests.
2. There are as many places for all providers together as the process has cores, at least 3 (1 on one core): half the
   PHP threads, three of four on two cores. One provider gets three quarters of them at most.
3. With no place free a request waits at most 3 seconds, and only while a holder is younger than 1.5 seconds.
4. A request that gets no place is not sent. The person is told that the sign-in service is not answering.
5. A place is held in the shared cache, frees itself after 30 seconds and is never taken inside a transaction.

## Context

A PHP thread serves one request at a time, and there are two per CPU core. A provider that does not answer holds a
thread for up to 10 seconds, so a few sign-in starts held all of them and the health check was not answered in time.

## Rejected alternatives

- Shorter time limits: enough starts still hold every thread, and slow providers fail.
- A short fixed wait for everybody: either a burst at a healthy provider is turned away, or a silent one keeps threads
  waiting.
- More PHP threads: the same number of starts more fills them.
- Asking the provider from the queue: a sign-in is a redirect that the person waits for.

## Consequences

A silent provider costs its own sign-ins; another one keeps at least one place, unless two are silent at once. A
provider that answers in more than 1.5 seconds turns requests away when all its places are taken. An operator who
starts fewer threads than two per core (`FRANKENPHP_CONFIG`) gets places beside that number. Connection tests of the
operator at services behind connections do not take a place.

## Enforced by

`tests/Feature/Identity/ProviderSlotsTest.php`.

## Revisit when

The web server gets a way to keep threads for some routes, or a sign-in no longer calls the provider in the request.

## References

- Issue [#34](https://github.com/strausmann/tesserarr/issues/34)
