<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0049: AGPL-3.0-or-later with a CLA; the JMAP client package stays MIT

- **Status:** accepted
- **Date:** 2026-11-24
- **Deciders:** maintainer
- **Applies to:** the licence of the repository and of `packages/laravel-jmap-client/`
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0050](0050-the-repository-is-public.md), [ADR-0054](0054-mail-over-smtp-or-jmap-with-optional-pgp.md)

## Decision

1. Tesserarr is licensed under AGPL-3.0-or-later.
2. Contributions need the Contributor License Agreement in `CLA.md`.
3. `packages/laravel-jmap-client` is licensed under MIT, so that it can be used in projects under any licence.
4. Third-party files keep their own licence; `REUSE.toml` names them.
5. Dependencies are limited to the licences of `licence-policy.yml`.

## Context

The repository started under MIT. The licence and the agreement were changed to the ones the maintainer's project
Labelyard uses.

## Rejected alternatives

- MIT for the whole repository: the previous licence.

## Consequences

Who offers a changed Tesserarr over a network has to offer its source. A contributor has to sign the agreement before
a contribution is merged. Code from the AGPL part cannot be copied into the MIT package.

## Enforced by

The checks `REUSE — licensing of every file`, `Licence gate (composer, npm)` and, on `main`, `license/cla`.

## Revisit when

A part of Tesserarr is to be offered under another licence.

## References

- `LICENSE`, `CLA.md`, `licence-policy.yml`, `CONTRIBUTING.md`
