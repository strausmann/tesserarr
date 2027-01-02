---
title: Reverse proxy
description: Put HTTPS in front of the web interface and pass the real client address.
---

The image serves plain HTTP on port `8080`. In front of it belongs a reverse proxy that terminates HTTPS, for example
Caddy, Traefik or nginx.

- Forward the whole host to port `8080` of the `web` container, WebSocket upgrades included: live updates use them, under
  the path `/app`, which the web server forwards to the `reverb` container. The proxy needs no rule of its own for it. Forwarded is exactly `/app/<app key>` as sent: letters, digits, `.`, `_`, `~`, `+`, `=` and `-`; anything else under `/app`, encoded dots and slashes included, answers 404.
- Pass the client address in `X-Forwarded-For` and list the proxy in `TESSERARR_TRUSTED_PROXIES`, so the access log and
  the sign-in throttling see the real address ([configuration](/tesserarr/install/configuration/)).
- Set `APP_URL` to the public `https://` address.
- Do not set the security headers at the proxy: the instance sends them itself, see [Security headers](/tesserarr/install/security-headers/).

## Which address to trust

The web server listens on `127.0.0.1:8080` of the host only. What to put into `TESSERARR_TRUSTED_PROXIES` depends on
where the proxy runs.

**Proxy on the host.** `web` sees it as the gateway of the stack's network:

```bash
docker network inspect tesserarr_default -f '{{(index .IPAM.Config 0).Gateway}}'
```

It prints one address. Docker may give the network another range after `docker compose down`, so fix the range in
`compose.override.yaml` and use that gateway:

```yaml
networks:
  default:
    ipam:
      config:
        - subnet: 192.0.2.0/24
          gateway: 192.0.2.1
```

`192.0.2.0/24` is a range reserved for examples: use a private range nothing else on your network uses.

Docker cannot change the range of an existing network, so the whole stack stops once. Do not use `up -d` alone here: it
replaces the network under the running database, and the stack stays down. Run:

```bash
docker compose down
docker compose up -d --wait
docker network inspect tesserarr_default -f '{{(index .IPAM.Config 0).Gateway}}'
```

The data stays in `./data`. The last line prints the gateway of your range:

```text
192.0.2.1
```

**Proxy in a container.** It cannot reach `127.0.0.1` of the host. Add it to the override file with a network it shares
with `web` only and a fixed address, as [for a tunnel connector](/tesserarr/install/tunnels/#give-the-connector-a-network-of-its-own),
forward to `http://web:8080` and trust that address. If the proxy runs in another compose project, join that network
there as `external` and give the proxy a fixed address in it.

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

## What counts as one client address

Limits per address count one *source*, and the address is put in one form first:

- An IPv4-mapped address (`::ffff:203.0.113.7`) and an address of the NAT64 prefix (`64:ff9b::/96`) count as the IPv4
  address inside it. A zone identifier (`fe80::1%eth0`) is cut off, and the spelling of an IPv6 address does not matter.
- **Every IPv6 address counts as its /64 network**, public, unique local (`fc00::/7`) and link-local (`fe80::/10`) alike;
  only the loopback `::1` stays whole. A device chooses the lower 64 bits freely, on a home network as on the internet,
  so a limit per full address would limit nothing. There is no exception for a private range or an overlay, and no
  setting for it.
- **What that means for you:** all machines that share one IPv6 prefix count as one source, as IPv4 behind a NAT does:
  the machines of a home network or a site, and the peers of an overlay or mesh VPN that gives them one prefix. They
  share the sign-in limit (30 a minute) and the token path (600 requests a minute).
- **New sessions:** a request for a page that brings no session of its own (no cookie, or one of a session that ended)
  starts one. One source starts at most 600 a minute and gets `429` beyond; a browser whose session is there does not
  count. A proxy you have not named as trusted makes all visitors one source.
- **Satellites:** an idle satellite makes about 14 requests a minute (a heartbeat every 30 seconds, a job request every
  5 seconds). About 40 satellites behind one prefix stay under the 600 a minute of the token path; indexing adds the
  requests for its batches, so plan for fewer if many of them index at the same time. Other API clients behind the same
  prefix count with them.

The counters hold only a keyed hash of the address, never the address itself.

Request bodies are limited twice: the image's web server refuses bodies above 1.25 MiB, and the application refuses bodies
above 64 KiB with `413`, on every address and before it reads them. A few routes take more, each behind its sign-in: an
invitation or your own PGP key 80 KiB, a satellite's job result 270 000 bytes, the logo of a sign-in provider 272 KiB,
and index batches, bulk changes of shares and the import from Plex up to about 1.1 MiB. A proxy limit below 1.25 MiB cuts
into these; a higher one has no effect.

The web server reads a request completely before PHP starts on it and collects the answer before sending it, so a slow
connection does not keep PHP busy. The limits in time:

| What | Time | Then |
|---|---|---|
| A request body arrives (counted from the end of its headers) | 10 seconds | `408` or the connection is closed |
| The client takes nothing of an answer | about 1 minute | the connection is closed |
| An answer is taken completely | 120 seconds at most | the connection is closed |
| An open connection waits for the next request | 2 minutes | the connection is closed |

A body needs a `Content-Length`: one that holds data and is sent without it (chunked) is refused with `411`, because a
broken one would look complete. An empty chunked body, one that breaks off before its first byte and an HTTP/1.0 request
without a length reach the application as a request without a body. Browsers, the satellite, `curl` and Python
`requests` send the length, except when a script streams a body of unknown size. A proxy in front has to pass it on.

### Memory

Bodies and answers are held in memory while they are under way. The compose file limits the `web` container to 2 GiB
(`TESSERARR_WEB_MEMORY`), and the web server takes 70 % of that limit as the limit of its own heap, which leaves room for
PHP. Measured with this setup:

- 2 GiB held in every measurement: 2,000 clients that never read and 400 unfinished bodies of 1.25 MiB at the same
  moment, also next to normal use (peak about 1.6 GiB).
- 1 GiB held either one of the two only on a server that was otherwise idle. Next to normal use, or shortly after a wave
  of clients that never read, the bodies killed the container.

With less than 2 GiB such an attack can restart the container. Beyond the measured numbers it can do so with 2 GiB, too.
The container then starts again (`restart: unless-stopped`), and sign-ins of the moment are lost.
Nothing in the container limits the number of connections or requests. If Tesserarr is reachable from the internet, your
proxy must limit both connections and requests per visitor: in a measurement, 1,000 simultaneous plain page views from
one address delayed answers by more than 10 seconds.

A request address above 8 KiB is answered with `414`, and a `Referer` header above 2 KiB is ignored.

A body sent as JSON that is none is refused with `400` (`invalid_json`) before anything happens. A body above 64 KiB on
one of the routes with a larger limit also gets `400` when it nests deeper than 32 levels (`invalid_json`) or holds more
than 20,000 objects and lists or 100,000 entries (`json_too_complex`). In the interface, a `413`, `414` or `415` shows as a short notice,
and what you typed stays.

## Check it

```bash
curl -s https://media.example.org/up
docker compose logs web --tail 1
```

```text
ok
web-1  | 203.0.113.7 - - [29/Dec/2026:22:22:14 +0000] "GET /up HTTP/1.1" 200 2 "-" "curl/8.14.1"
```

The line starts with the address of the client. When it shows the address of the proxy, put exactly that address into
`TESSERARR_TRUSTED_PROXIES`, run `docker compose up -d` and check again.
