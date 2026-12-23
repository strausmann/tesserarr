<!--
SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# ADR-0023: Security headers and an enforced Content Security Policy

- **Status:** accepted
- **Date:** 2026-12-23
- **Supersedes:** none
- **Superseded by:** none
- **Revises:** none
- **Revised by:** none
- **Related:** [ADR-0007](0007-session-for-the-interface-tokens-for-other-systems.md),
  [ADR-0010](0010-forward-auth-as-a-second-entry-path.md)

## Context

The interface has a sign-in, sessions, passkeys and links that carry a token. Without a policy, one injected script
would have the run of the page. The interface has no inline script, so a policy that forbids all of them costs nothing.

## Decision

1. **Every answer** carries the headers, from one class: `App\Http\Security\SecurityHeaders`, applied by the global
   middleware `AddSecurityHeaders` (outermost, so a 404 without a route, a refused host and an error page carry them).
   What Caddy answers itself (files, 304, its own errors) gets the same set from `docker/Caddyfile`, except HSTS, written
   with `?` so it is only a default and never replaces what PHP sent.
2. **Three policies**, enforced, never report-only: the *page* policy (`default-src 'none'`; scripts only from this
   origin, no inline script, `style-src` with the nonce of the request; `object-src 'none'`, `base-uri 'none'`,
   `form-action 'self'`, `frame-ancestors 'none'`), the *reference* policy for `/docs/api` only (scripts by nonce, and
   `style-src 'unsafe-inline'`, because Scalar writes style elements while it runs), and the *data* policy for
   everything that is not a page (nothing may load).
3. **No `unsafe-inline` and no `unsafe-eval` for scripts, anywhere.** The one place that allows inline styles is
   `/docs/api`. The nonce is made per request and never reused; Inertia gets it for its progress bar from the tags Vite
   prints (`lib/csp.ts`), not from a meta tag. The `Link` preload header is no longer sent (it named every asset with
   the nonce, about 4 KiB, and a default nginx in front answered 502 "upstream sent too big header"); the page names
   the same files in its own tags.
4. Also on every answer: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: same-origin` (a
   link to another site gets no Referer, so no invitation or recovery link and no address of the instance leaves it),
   and a `Permissions-Policy` that switches off what the interface never uses and keeps `publickey-credentials-*` and
   `clipboard-write` for this origin.
5. **HSTS is off as shipped.** It holds for the host name on every port and service, so the operator opts in with
   `TESSERARR_HSTS_MAX_AGE` (seconds). Then it is sent only when the request is recognised as https: directly, or
   through `X-Forwarded-Proto` from a proxy named in `TESSERARR_TRUSTED_PROXIES`. `0` sends `max-age=0`, the
   withdrawal; empty or not set sends nothing, and so does anything that is not a whole number of seconds (`300s`, `-5`,
   a word), which the self-test check `hsts` and the log at start report; a negative number is never read as `0`. Never `includeSubDomains` or `preload` (those decide for a domain the
   instance does not own).
6. **A new source** is added in one place: the table of the policy in `SecurityHeaders`, with its reason, and the pinned
   text in `tests/Feature/Security/SecurityHeadersTest.php`; the test fails until both agree. The one conditional
   source is the origin of the Vite dev server, added only in the `local` environment while its hot file exists. Only
   the maintainer changes a policy, by a new ADR that supersedes this one. A proxy in front passes the headers of the
   instance on unchanged and sets none of the same name. Measured in the review of the PR with Caddy: a header set in `header_down` replaces
   ours, so a looser policy at the proxy is the one the browser gets, and `header_down -Field` removes ours. Only a
   proxy that appends a second `Content-Security-Policy` leaves ours standing (the browser enforces both).
7. **The browser is the test.** Every e2e test fails when the browser reports a policy violation on any page it visits
   (`e2e/support/test.ts`), and `e2e/security-headers.spec.ts` shows that an injected script, handler, `eval` and style
   attribute do not run, that another origin cannot frame the interface and that no Referer leaves.

## Rejected alternatives

- Report-only first: nothing reaches the browser's enforcement, and there is no endpoint to read the reports.
- Hashes for the inline script of the reference: the text changes with the configuration, so the hash would need
  computing for every deployment; a nonce does not.
- `unsafe-inline` for styles on all pages: the interface needs it nowhere (one inline `style` attribute was replaced by
  a class).
- A `content` attribute with the nonce on a meta tag for Inertia: readable from the markup; the `nonce` property of a tag already does it. (Vite's own `meta[property=csp-nonce]` carries it in the `nonce` attribute only.)
- `Cross-Origin-Opener-Policy`/`Cross-Origin-Resource-Policy`: nothing the interface does needs them; revisit.

## Consequences

A library that writes an inline style or script without the nonce breaks and fails the e2e suite, which is the aim.
What a proxy does to the headers decides what the browser gets (point 6, the documentation lists the four cases): a
proxy that sets or replaces a header of the same name replaces ours, so a looser rule at the proxy wins; one that removes
it leaves the page without it; one that appends a second `Content-Security-Policy` leaves ours standing, and the browser
enforces both; a repeated `X-Content-Type-Options` or `Strict-Transport-Security` shows its value twice. The
documentation says to pass the headers on unchanged and to set none at the proxy. In local debug mode, the
framework's own exception page may not paint under the page policy.

## Enforced by

`tests/Feature/Security/SecurityHeadersTest.php`, `tests/Worker/SecurityHeadersTest.php` (a nonce never reaches the next
request of a worker), `e2e/security-headers.spec.ts`, and the violation guard of `e2e/support/test.ts` in every e2e
test.

## Revisit when

A feature needs a source the table does not name (a hosted font, an external image), the API reference drops Scalar,
or `style-src 'unsafe-inline'` can leave `/docs/api`.

## References

- Issue [#279](https://github.com/strausmann/tesserarr/issues/279)
