<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0059: Private provider hosts come from the environment, and a used provider keeps its identity fields

- **Status:** accepted
- **Date:** 2026-12-08
- **Deciders:** maintainer
- **Applies to:** OpenID Connect providers, `TESSERARR_OIDC_PRIVATE_HOSTS`
- **Supersedes:** none
- **Superseded by:** none
- **Related:** [ADR-0031](0031-stored-secrets-stay-with-their-target.md),
  [ADR-0032](0032-what-the-browser-keeps-and-what-an-answer-tells.md)

## Decision

1. An OpenID Connect provider on a private address is reached only when its host name is listed in
   `TESSERARR_OIDC_PRIVATE_HOSTS`. No setting of the interface allows it.
2. Issuer and client ID of a provider cannot be changed once identities use it. A change is a new provider.
3. The logo of a provider is uploaded and served by Tesserarr, not loaded from an address the operator enters.

## Context

The operator of the interface and whoever runs the container are not always the same person. An identity is the pair of
provider and `sub`, so another issuer behind the same entry would hand accounts to other people.

## Rejected alternatives

- A switch in the interface for private addresses: it stays with whoever runs the container.
- A logo address: the sign-in page would load from elsewhere.

## Consequences

Moving a provider to another issuer means new links for its users. A local provider needs an environment variable.

## Enforced by

`tests/Feature/Identity/OidcEndpointPolicyTest.php`, `tests/Feature/Admin/OidcProviderSettingsTest.php`.

## Revisit when

A provider changes its issuer and its identities have to be carried over.

## References

- `website/src/content/docs/admin/login-methods.md`
