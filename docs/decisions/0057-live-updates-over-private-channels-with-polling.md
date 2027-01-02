<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0057: The interface updates live over private channels and falls back to polling

- **Status:** accepted
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** Reverb, broadcast channels, the interface
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0013](0013-satellite-pull-model.md),
  [ADR-0036](0036-pages-are-isolated-from-other-origins-and-the-entry-asks.md),
  [ADR-0047](0047-what-one-visitor-or-account-makes-the-server-keep.md)

## Decision

1. The interface gets changes over WebSocket from Laravel Reverb, shipped with the application.
2. Every channel is private. A channel of a page asks for the permission of that page, the channel of an account is
   for that account only.
3. Without a working connection, a page that shows state asks the server every 30 seconds.
4. A satellite never connects to the WebSocket server.

## Context

Status and jobs change while a page is open. A WebSocket does not get through every proxy or tunnel.

## Rejected alternatives

None recorded.

## Consequences

An installation runs one more process, and a reverse proxy has to forward the WebSocket path. Where it does not, the
interface still updates, later.

## Enforced by

`tests/Feature/Broadcasting/` and `resources/js/lib/live.test.ts`.

## Revisit when

Satellites need to be reached faster than their poll interval.

## References

- `website/src/content/docs/install/configuration.md`
