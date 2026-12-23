---
title: Security headers
description: What the instance sends to the browser, what a proxy in front must not set twice, and how to check it.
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
| `Permissions-Policy` | sensors, camera, microphone, location and the like off; passkeys and the clipboard on for this origin | the interface asks for nothing else |
| `Strict-Transport-Security` | `max-age=31536000`, only on https | see below |

Pages are also sent with `Cache-Control: private, no-cache`, because the nonce in them belongs to one answer.

### HSTS

`Strict-Transport-Security` is sent only when the request is recognised as https: directly, or through
`X-Forwarded-Proto: https` from a proxy named in `TESSERARR_TRUSTED_PROXIES`. Without a trusted proxy, an instance behind
a proxy sees plain http and sends none: the header would be wrong on a request that is not https, and a browser that
remembers it for an address that cannot do https locks itself out. There is no `includeSubDomains` and no `preload`:
they decide for a whole domain, and the instance does not own it. `TESSERARR_HSTS_MAX_AGE=0` turns it off, a smaller
number shortens it.

## What a proxy in front must not set twice

Two headers with the same name do not replace each other, the browser reads both.

| Header | A second one at the proxy |
| --- | --- |
| `Content-Security-Policy` | both policies apply, so only the stricter result counts. A proxy that sets its own cannot loosen ours, but may break the page if it forbids what the interface needs (for example `style-src` without the nonce). Do not set one. |
| `X-Content-Type-Options`, `X-Frame-Options` | `nosniff, nosniff` is read as unknown by some browsers. Do not add; if the proxy must set it, replace ours. |
| `Referrer-Policy` | the browser takes the last one; a looser one from the proxy lifts the protection of the links. Do not set one. |
| `Strict-Transport-Security` | set it at the proxy only when the instance cannot see https (`TESSERARR_TRUSTED_PROXIES` empty), and then once. With a trusted proxy, set `TESSERARR_HSTS_MAX_AGE` here and nothing there. |

If the proxy adds headers by default, switch that off for this host or let it replace ours (nginx
`proxy_hide_header`, Traefik a middleware without these fields, Caddy `header_down -Field`).

The headers of a page add up to about 2 KiB with the cookies, below the 4 KiB buffer a default nginx reads them with.
If a proxy answers `502` with "upstream sent too big header" in its log, raise its buffer (nginx `proxy_buffer_size`
and `proxy_buffers`) rather than removing a header.

## How to check

```sh
curl -sI https://tesserarr.example.org/login
```

The answer carries each header above exactly once. A line twice is a proxy that adds its own. For the policy of a page,
look for `script-src 'self'` and `frame-ancestors 'none'`, with no `unsafe-inline` and no `unsafe-eval` after
`script-src`. In the browser, the console shows a line starting `Refused to ...` when a policy is violated, and
the developer tools list the headers of every answer.

A new source for a script, an image or a connection is not added at the proxy but in the code, at one named place: the
table in `app/Http/Security/SecurityHeaders.php`, together with the pinned text in
`tests/Feature/Security/SecurityHeadersTest.php`. The test fails until both agree.
