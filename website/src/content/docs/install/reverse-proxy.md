---
title: Reverse proxy
description: Put HTTPS in front of the web interface and pass the real client address.
---

The image serves plain HTTP on port `8080`. In front of it belongs a reverse proxy that terminates HTTPS, for example
Caddy, Traefik or nginx.

- Forward the whole host to port `8080` of the `web` container, WebSocket upgrades included: live updates use them, under
  the path `/app`, which the web server forwards to the `reverb` container. The proxy needs no rule of its own for it.
- Pass the client address in `X-Forwarded-For` and list the proxy in `TESSERARR_TRUSTED_PROXIES`, so the access log and
  the sign-in throttling see the real address ([configuration](/tesserarr/install/configuration/)).
- Set `APP_URL` to the public `https://` address.
- Do not set the security headers a second time: the instance sends them itself, see [Security headers](/tesserarr/install/security-headers/).

## When the proxy is not trusted

The per-address limits count per client address: the token path (600 requests a minute, bad bearers included) and the
lock of the satellite routes. With `TESSERARR_TRUSTED_PROXIES` empty, every client behind the proxy has the proxy's
address and all share one counter, so bad requests from anyone lock out every legitimate token client.

The [self-test](/tesserarr/admin/status/) warns about it (check *Reverse proxy*). It looks at three things together:
the request carries `X-Forwarded-For`, the peer that sent it is not in `TESSERARR_TRUSTED_PROXIES`, and that peer is not
on a public address (a proxy sits next to the application, loopback or a private network; a client on the internet can
send the header too and does not count). A single request is no sign: it takes three counts, at least 30 seconds apart, within 15 minutes. Once shown, the
warning stands as long as such requests keep coming, and disappears by itself 15 minutes after the last one (up to 30
seconds sooner), or when the list changes.

!!! note "A warning does not always mean a proxy"
    Anyone on the private side of the network can send `X-Forwarded-For` by hand, and without a proxy that is all the
    warning sees. It stores only a count, never an address or a header value, so it cannot tell you who. Behind a proxy,
    add its address to `TESSERARR_TRUSTED_PROXIES`.

Request bodies are limited twice: the image's web server refuses bodies above 2 MiB, the application refuses bodies
above 64 KiB on `/api/` with `413`. A proxy limit below these values breaks nothing; a higher one has no effect.
