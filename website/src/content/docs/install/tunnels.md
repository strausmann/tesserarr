---
title: Behind CGNAT or DS-Lite
description: Make the central instance reachable through Pangolin, Cloudflare Tunnel or Tailscale Funnel, WebSockets included.
---

Friends, their arr apps and your satellites must reach the central instance. Syncthing itself gets through on its own
relays, but the web interface and the API need a reachable address. Tesserarr has no relay of its own (decision record
0014): when your connection has no public IPv4 address, put a tunnel in front of it.

| Tunnel | Fits when | Address |
| --- | --- | --- |
| [Pangolin](#pangolin) | you run your own tunnel server on a small cloud VM | your domain |
| [Cloudflare Tunnel](#cloudflare-tunnel) | your domain is at Cloudflare | your domain |
| [Tailscale Funnel](#tailscale-funnel) | your homelab is in a tailnet already | a `*.ts.net` name |

**What we tested:** the stack side, with a stand-in connector on its own compose network: the trusted proxy address, the
client address in the access log, the WebSocket upgrade and its origin check. The three services themselves were not run
with an account; what this page says about them follows the linked documentation of their makers.

## What every tunnel needs

- Send the whole host to port `8080` of the `web` container, WebSocket upgrades included. Live updates use the path
  `/app`; no rule of its own is needed.
- Keep the public host name in the `Host` header. The instance refuses other hosts.
- Set `APP_URL` to the public `https://` address.
- Set `TESSERARR_TRUSTED_PROXIES` to the address the `web` container sees the connector at, and nothing wider.
- Do not put a login of the tunnel service in front of Tesserarr: satellites and API tokens cannot pass it. Tesserarr has
  its own sign-in.
- Do not add security headers at the tunnel, the instance [sends them itself](/tesserarr/install/security-headers/).

## Give the connector a network of its own

For a connector that runs as a container, create `compose.override.yaml` next to `compose.yaml`. Compose reads it on its
own. The connector gets a network `edge` that it shares with `web` only, so it cannot reach the database, and it reads its
secrets from a file of its own, `tunnel.env`, which the other containers never see. `192.0.2.0/24` is a range reserved
for examples: replace it, here and below, with a private range that nothing else on your network uses.

```yaml
networks:
  edge:
    ipam:
      config:
        - subnet: 192.0.2.0/24
          ip_range: 192.0.2.128/25
          gateway: 192.0.2.1
services:
  web:
    networks:
      default: {}
      edge: {}
  tunnel:
    image: <connector image, see below>
    restart: unless-stopped
    env_file:
      - tunnel.env
    networks:
      edge:
        ipv4_address: 192.0.2.10
```

Create `tunnel.env` with `chmod 600`, set `TESSERARR_TRUSTED_PROXIES=192.0.2.10` in `.env` and run
`docker compose up -d`. The connector reaches the instance at `http://web:8080`. Check the separation:

```bash
docker compose exec tunnel getent hosts postgres || echo "postgres: not reachable"
```

```text
postgres: not reachable
```

Some connector images have no shell; then `docker compose config` shows the networks of each service.

## Pangolin

1. In Pangolin, create a [site](https://docs.pangolin.net/manage/sites/install-newt) and take its endpoint, id and secret.
2. Put them into `tunnel.env`:

```text
PANGOLIN_ENDPOINT=https://pangolin.example.org
NEWT_ID=...
NEWT_SECRET=...
```

3. In the override file use `image: fosrl/newt:<version>` for the `tunnel` service (a version from the
   [releases](https://github.com/fosrl/newt/releases)).
4. Create an [HTTP resource](https://docs.pangolin.net/manage/resources/public/http-https) on your domain with the
   target `http`, `web`, `8080`. Then open the resource, go to **Authentication** and turn off
   **Use Platform SSO** (and every other sign-in method you added), so that the
   [authentication](https://docs.pangolin.net/manage/resources/public/authentication) page shows none.
5. A target health check that calls the container by name needs that name in `TESSERARR_TRUSTED_HOSTS`, see
   [Configuration](/tesserarr/install/configuration/).

Pangolin serves its resources through Traefik, which
[passes WebSocket connections on without extra settings](https://doc.traefik.io/traefik/expose/overview/).

## Cloudflare Tunnel

1. In the Cloudflare dashboard,
   [create a tunnel](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/get-started/create-remote-tunnel/)
   and copy its token.
2. Put it into `tunnel.env` as `TUNNEL_TOKEN=...`.
3. In the override file use these lines for the `tunnel` service (a version from the
   [releases](https://github.com/cloudflare/cloudflared/releases)):

```yaml
    image: cloudflare/cloudflared:<version>
    command: tunnel --no-autoupdate run
```

4. Add a published application with your host name and the service URL `http://web:8080`. Leave
   [HTTP Host Header](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/configure-tunnels/cloudflared-parameters/origin-parameters/)
   empty. Add no Cloudflare Access application for this host name.
5. Check that [WebSockets](https://developers.cloudflare.com/network/websockets/) are on for the domain. Cloudflare
   closes a socket that carries no data for a while; live updates send their own pings.

Cloudflare passes the visitor's address on in
[`X-Forwarded-For`](https://developers.cloudflare.com/fundamentals/reference/http-headers/). Cloudflare ends the TLS
connection, so it can read the traffic.

## Tailscale Funnel

Funnel [needs MagicDNS, HTTPS certificates and the `funnel` node attribute](https://tailscale.com/kb/1223/funnel) and
publishes on port 443, 8443 or 10000 under a `*.ts.net` name. With Tailscale installed on the Docker host, no connector
container is needed. Put only this into `compose.override.yaml`:

```yaml
networks:
  default:
    ipam:
      config:
        - subnet: 192.0.2.0/24
          gateway: 192.0.2.1
```

Set `APP_URL=https://<machine>.<tailnet>.ts.net` and `TESSERARR_TRUSTED_PROXIES=192.0.2.1` (the host, seen from the
container), run `docker compose down` and `docker compose up -d` (an existing network is not changed in place), then
publish the port:

```bash
tailscale funnel --bg 8080
tailscale funnel status
```

`status` lists your `*.ts.net` address with the proxy target `http://127.0.0.1:8080`. See the
[command reference](https://tailscale.com/docs/reference/tailscale-cli/funnel). Tailscale keeps the `Host` header and sets
`X-Forwarded-For`, `X-Forwarded-Host` and `X-Forwarded-Proto`
([source code](https://github.com/tailscale/tailscale/blob/main/ipn/ipnlocal/serve.go)). Its documentation does not
mention WebSockets, so run the check below.

Every process on the host that can reach the port appears under the same gateway address. Keep the port bound to
`127.0.0.1`.

## Check it

From outside your network, with your own host name and the value of `REVERB_APP_KEY` (it is not a secret, every page
gets it). `curl` stays connected on the socket and stops after five seconds:

```bash
curl -s https://media.example.org/up
curl -s -i --http1.1 --max-time 5 -H "Connection: Upgrade" -H "Upgrade: websocket" \
  -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: AAAAAAAAAAAAAAAAAAAAAA==" \
  -H "Origin: https://media.example.org" "https://media.example.org/app/<REVERB_APP_KEY>?protocol=7"
```

```text
ok
HTTP/1.1 101 Switching Protocols
...
{"event":"pusher:connection_established","data":"{\"socket_id\":\"...\",\"activity_timeout\":30}"}
```

Then look at what address the instance saw, and run the self-test after a few minutes of use:

```bash
docker compose logs web --tail 5
docker compose exec web php artisan tesserarr:selftest
```

The access log line starts with the visitor's public address, not with `192.0.2.…`. The self-test keeps
`OK    proxy          No sign of a reverse proxy that is not trusted.`

## Back up, update and remove the connector

**Back up:** `tunnel.env` and `compose.override.yaml`. The connectors keep nothing else that you need: Newt and
`cloudflared` take their credentials from `tunnel.env`, and the tunnel itself is defined at the service. Tailscale on the
host keeps its identity and its Funnel settings in its own state folder (`/var/lib/tailscale`); after a new installation
of the host, sign in again and repeat `tailscale funnel --bg 8080`.

**Update:** set the new version in the override file, then

```bash
docker compose pull tunnel
docker compose up -d tunnel
docker compose logs tunnel --tail 5
```

The log reports a connection to your tunnel service. Run the [check](#check-it) again. Tailscale updates with the
packages of the host.

**Remove:** first delete the resource (Pangolin) or the published application and the tunnel (Cloudflare), so that the
address stops answering. Then delete the `tunnel` service, the `edge` network and the `web` lines from the override file,
delete `tunnel.env`, empty `TESSERARR_TRUSTED_PROXIES` in `.env` and run `docker compose up -d --remove-orphans`.
For Tailscale run `tailscale funnel reset` and check with `tailscale funnel status` that nothing is listed.
