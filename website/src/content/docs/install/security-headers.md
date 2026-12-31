---
title: Security headers
description: What the instance sends to the browser, what a proxy in front must leave alone, and how to check it.
---

Every answer of the instance carries security headers. The decision and its reasons are in
[ADR-0023](https://github.com/strausmann/tesserarr/blob/main/docs/decisions/0023-security-headers-and-an-enforced-content-security-policy.md).

## What the instance sends

| Header | Value | Why |
| --- | --- | --- |
| `Content-Security-Policy` | pages: scripts only from this origin, no inline script, no `eval`, styles by nonce, no framing, no `<base>`, no plug-ins; the API reference `/docs/api` has its own, wider style rule; everything that is not a page: nothing may load | an injected script does not run |
| `X-Content-Type-Options` | `nosniff` | the browser never guesses a type, files included |
| `X-Frame-Options` | `DENY` | the same as `frame-ancestors 'none'` for old browsers |
| `Referrer-Policy` | `same-origin` | a link to another site carries no `Referer`, so no invitation or recovery link leaves the instance |
| `Cross-Origin-Resource-Policy` | `same-origin` | no page of another origin loads an answer of the application (an image, a script, a `fetch` without CORS) |
| `Cross-Origin-Opener-Policy` | `same-origin`, on pages; only over https (by `APP_URL` or the request) and on `localhost`, a browser ignores it elsewhere | a page of another origin that opened one of ours holds no handle on that window |
| `Permissions-Policy` | sensors, camera, microphone, location and the like off; passkeys and the clipboard on for this origin | the interface asks for nothing else |
| `Strict-Transport-Security` | only if you ask for it, see below | off as shipped |

Pages are also sent with `Cache-Control: private, no-store`: the nonce in them belongs to one answer, and a page may
go on to show the pages of an account without another load, so no copy of it is kept.

## Back after signing out

The interface keeps the pages a person has seen in the browser history, so that Back is instant.

- Over https (and on `localhost`) these entries are encrypted. A tab drops its key, so that Back asks the server again,
  as soon as it hears of a change: on a page without an account, on an answer for another account, when the live
  connection of a page (status, satellites) is refused after a lock or a sign-out, and when the idle time of the sign-in
  (`SESSION_LIFETIME`) has passed without an answer.
- Over plain http a browser cannot encrypt. The interface then shows no kept page at all: Back loads the page from the
  server.

Other tabs of the same browser follow: before Back shows anything, a tab drops its key when another tab has heard of
another account or of none.

A tab cannot act on what it has not heard. When a sign-in is ended on the server (a lock, a reset, a sign-out from
elsewhere) and no tab of the browser makes a request, a page without a live connection keeps its key until the idle time
has passed: until then Back still shows the pages it has seen. What is on the screen stays until the next request.

### HSTS: off until you switch it on

`Strict-Transport-Security` makes a browser use https only for a host name. It holds for **every port and every
service under that name**: if the instance is at `https://nas.example` and another service answers at
`http://nas.example:8096`, or you reach the same name over plain http in the LAN, the browser stops speaking http to
both for the whole period. That is why the instance sends nothing until you choose.

`TESSERARR_HSTS_MAX_AGE` is the number of seconds:

- not set or empty: nothing is sent (the default);
- a number: `max-age=<number>`, and only when the request is recognised as https: directly, or through
  `X-Forwarded-Proto: https` from a proxy named in `TESSERARR_TRUSTED_PROXIES`. Without a trusted proxy an instance
  behind a proxy sees plain http and sends nothing;
- `0`: sends `max-age=0`, which tells a browser to forget what it remembers. Leaving the value out does **not** do
  that: a browser keeps what it has been told until the period ends.

Start with a short value (`300`, five minutes), check that every service under the name still works, then raise it.
There is no `includeSubDomains` and no `preload`: they decide for a whole domain, and the instance does not own it.

## What a proxy in front must leave alone

Pass the headers of the instance on unchanged, and set none of the same name at the proxy. What happens otherwise:

| What the proxy does | Result |
| --- | --- |
| sets or replaces a header of the same name (measured with Caddy: `header_down`) | it **replaces** ours: a looser `Content-Security-Policy` or `Referrer-Policy` at the proxy is the one the browser gets |
| removes it | the browser gets none: the protection is gone |
| appends a second `Content-Security-Policy` | the browser enforces both, so only the stricter result counts; this is the one case that cannot loosen ours, and it can still break the page if it forbids what the interface needs (for example `style-src` without the nonce) |
| appends a second `X-Content-Type-Options` or `Strict-Transport-Security` | the value appears twice (`nosniff, nosniff`); some browsers read that as unknown |

Measured is the first row (Caddy `header_down`, replaces) and the second (`header_down -Field`, removes). The last two rows follow from how a browser treats a header sent twice; no particular proxy was measured for them. If the proxy adds headers to every host by default, switch that off for this host. For HSTS, set
`TESSERARR_HSTS_MAX_AGE` here and set none at the proxy. If a proxy truly has to speak for the instance (it ends TLS
and the instance does not see https), name it in `TESSERARR_TRUSTED_PROXIES` instead of setting HSTS there.

The headers of a page add up to about 2 KiB with the cookies, below the 4 KiB buffer a default nginx reads them with.
If a proxy answers `502` with "upstream sent too big header" in its log, raise its buffer (nginx `proxy_buffer_size`
and `proxy_buffers`) rather than removing a header.

## How to check

```sh
curl -sI https://tesserarr.example.org/login
```

Run it once against the instance directly (`http://<container>:8080/login`) and once through the proxy. The two answers
carry the same security headers, each exactly once, with the same values. A difference is the proxy; a line twice is a
proxy that adds its own. For the policy of a page, look for `script-src 'self'` and `frame-ancestors 'none'`, with no
`unsafe-inline` and no `unsafe-eval` after `script-src`. In the browser, the console shows a line starting
`Refused to ...` when a policy is violated, and the developer tools list the headers of every answer.

A new source for a script, an image or a connection is not added at the proxy but in the code, at one named place: the
table in `app/Http/Security/SecurityHeaders.php`, together with the pinned text in
`tests/Feature/Security/SecurityHeadersTest.php`. The test fails until both agree.

## Check it

```bash
curl -sI https://media.example.org/login
```

```text
HTTP/2 200
content-security-policy: default-src 'none'; script-src 'self'; ...
x-content-type-options: nosniff
x-frame-options: DENY
referrer-policy: same-origin
```
