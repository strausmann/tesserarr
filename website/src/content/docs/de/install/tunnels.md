---
title: Hinter CGNAT oder DS-Lite
description: Die Zentrale über Pangolin, Cloudflare Tunnel oder Tailscale Funnel erreichbar machen, samt WebSockets.
---

Freunde, ihre Arr-Dienste und deine Satelliten müssen die Zentrale erreichen. Syncthing selbst kommt über seine eigenen
Relays durch, die Weboberfläche und die API brauchen aber eine erreichbare Adresse. Tesserarr hat kein eigenes Relay
(Entscheidung 0014): Hat dein Anschluss keine öffentliche IPv4-Adresse, setz einen Tunnel davor.

| Tunnel | Passt, wenn | Adresse |
| --- | --- | --- |
| [Pangolin](#pangolin) | du einen eigenen Tunnel-Server auf einer kleinen Cloud-VM betreibst | deine Domain |
| [Cloudflare Tunnel](#cloudflare-tunnel) | deine Domain bei Cloudflare liegt | deine Domain |
| [Tailscale Funnel](#tailscale-funnel) | dein Homelab schon in einem Tailnet ist | ein Name unter `*.ts.net` |

**Was wir getestet haben:** die Seite des Stacks, mit einem Ersatz-Connector im Compose-Netz: die vertraute
Proxy-Adresse, die Client-Adresse im Zugriffslog, das WebSocket-Upgrade und dessen Herkunftsprüfung. Die drei Dienste
selbst sind nicht mit einem Konto gelaufen; was hier über sie steht, folgt der verlinkten Dokumentation der Anbieter.

## Was jeder Tunnel braucht

- Den ganzen Host an Port `8080` des Containers `web` weiterleiten, samt WebSocket-Upgrades. Die Live-Aktualisierung
  nutzt den Pfad `/app`; eine eigene Regel ist nicht nötig.
- Den öffentlichen Hostnamen in der Kopfzeile `Host` behalten. Die Instanz weist andere Hosts ab.
- `APP_URL` auf die öffentliche `https://`-Adresse setzen.
- `TESSERARR_TRUSTED_PROXIES` auf die Adresse setzen, unter der der Container `web` den Connector sieht, und nicht weiter.
- Keine Anmeldung des Tunnel-Dienstes vor Tesserarr setzen: Satelliten und API-Token kommen daran nicht vorbei.
  Tesserarr hat seine eigene Anmeldung.
- Am Tunnel keine Sicherheits-Kopfzeilen ergänzen, die Instanz [sendet sie selbst](/tesserarr/de/install/security-headers/).

## Dem Connector eine feste Adresse geben

Läuft der Connector als Container, leg `compose.override.yaml` neben `compose.yaml` an. Compose liest die Datei von
selbst. `192.0.2.0/24` ist ein für Beispiele reservierter Bereich: Ersetz ihn, hier und unten, durch einen privaten Bereich, den in deinem Netz nichts anderes nutzt.

```yaml
networks:
  default:
    ipam:
      config:
        - subnet: 192.0.2.0/24
          ip_range: 192.0.2.128/25
          gateway: 192.0.2.1
services:
  tunnel:
    image: <Connector-Image, siehe unten>
    restart: unless-stopped
    networks:
      default:
        ipv4_address: 192.0.2.10
```

Setz dann `TESSERARR_TRUSTED_PROXIES=192.0.2.10` in der `.env` und führe `docker compose down` und
`docker compose up -d` aus: Ein vorhandenes Netz wird nicht im Betrieb geändert. Der Connector erreicht die Instanz unter
`http://web:8080`.

## Pangolin

1. Leg in Pangolin eine [Site](https://docs.pangolin.net/manage/sites/install-newt) an und nimm Endpunkt, ID und Secret.
2. Nutz diesen Dienst in der Override-Datei, mit den drei Werten in der `.env`:

```yaml
  tunnel:
    image: fosrl/newt
    restart: unless-stopped
    environment:
      PANGOLIN_ENDPOINT: ${PANGOLIN_ENDPOINT}
      NEWT_ID: ${NEWT_ID}
      NEWT_SECRET: ${NEWT_SECRET}
    networks:
      default:
        ipv4_address: 192.0.2.10
```

3. Leg eine [HTTP-Ressource](https://docs.pangolin.net/manage/resources/public/http-https) auf deiner Domain an, mit dem
   Ziel `http`, `web`, `8080`, und schalte ihre
   [Authentifizierung](https://docs.pangolin.net/manage/resources/public/authentication) aus.
4. Ein Target-Health-Check, der den Container beim Namen ruft, braucht diesen Namen in `TESSERARR_TRUSTED_HOSTS`, siehe
   [Konfiguration](/tesserarr/de/install/configuration/).

Pangolin liefert seine Ressourcen über Traefik aus, das
[WebSocket-Verbindungen ohne weitere Einstellung durchreicht](https://doc.traefik.io/traefik/expose/overview/).

## Cloudflare Tunnel

1. [Leg im Cloudflare-Dashboard einen Tunnel an](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/get-started/create-remote-tunnel/)
   und kopier sein Token.
2. Nutz diesen Dienst in der Override-Datei, mit `TUNNEL_TOKEN` in der `.env`:

```yaml
  tunnel:
    image: cloudflare/cloudflared
    restart: unless-stopped
    command: tunnel --no-autoupdate run
    environment:
      TUNNEL_TOKEN: ${TUNNEL_TOKEN}
    networks:
      default:
        ipv4_address: 192.0.2.10
```

3. Füg eine veröffentlichte Anwendung mit deinem Hostnamen und der Service-URL `http://web:8080` hinzu. Lass den
   [HTTP Host Header](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/configure-tunnels/cloudflared-parameters/origin-parameters/)
   leer.
4. Prüf, dass [WebSockets](https://developers.cloudflare.com/network/websockets/) für die Domain eingeschaltet sind.
   Cloudflare schließt eine Verbindung, über die eine Weile keine Daten laufen; die Live-Aktualisierung sendet selbst Pings.

Cloudflare reicht die Adresse der Besucher in
[`X-Forwarded-For`](https://developers.cloudflare.com/fundamentals/reference/http-headers/) weiter. Cloudflare beendet
die TLS-Verbindung und kann den Verkehr also lesen.

## Tailscale Funnel

Funnel [braucht MagicDNS, HTTPS-Zertifikate und das Node-Attribut `funnel`](https://tailscale.com/kb/1223/funnel) und
veröffentlicht auf Port 443, 8443 oder 10000 unter einem Namen unter `*.ts.net`. Ist Tailscale auf dem Docker-Host
installiert, braucht es keinen Connector-Container:

```yaml
networks:
  default:
    ipam:
      config:
        - subnet: 192.0.2.0/24
          gateway: 192.0.2.1
```

Schreib nur das in `compose.override.yaml`, setz `APP_URL=https://<rechner>.<tailnet>.ts.net` und
`TESSERARR_TRUSTED_PROXIES=192.0.2.1` (der Host, aus Sicht des Containers), leg den Stack neu an und veröffentliche
dann den Port:

```bash
tailscale funnel --bg 8080
tailscale funnel status
```

`status` zeigt deine Adresse unter `*.ts.net` mit dem Proxy-Ziel `http://127.0.0.1:8080`. Siehe die
[Befehlsreferenz](https://tailscale.com/docs/reference/tailscale-cli/funnel). Tailscale behält die Kopfzeile `Host` und
setzt `X-Forwarded-For`, `X-Forwarded-Host` und `X-Forwarded-Proto`
([Quelltext](https://github.com/tailscale/tailscale/blob/main/ipn/ipnlocal/serve.go)). Die Dokumentation erwähnt
WebSockets nicht, führ deshalb die Prüfung unten aus.

Jeder Prozess auf dem Host, der den Port erreicht, erscheint unter derselben Gateway-Adresse. Lass den Port an
`127.0.0.1` gebunden.

## Prüfe es

Von außerhalb deines Netzes, mit deinem Hostnamen und dem Wert von `REVERB_APP_KEY` (er ist kein Geheimnis, jede Seite
bekommt ihn). `curl` bleibt mit dem Socket verbunden und bricht nach fünf Sekunden ab:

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

Sieh dann nach, welche Adresse die Instanz gesehen hat, und führe nach ein paar Minuten Nutzung den Selbsttest aus:

```bash
docker compose logs web --tail 5
docker compose exec web php artisan tesserarr:selftest
```

Die Zeile im Zugriffslog beginnt mit der öffentlichen Adresse der Besucher, nicht mit `192.0.2.…`. Der Selbsttest
behält `OK    proxy          No sign of a reverse proxy that is not trusted.`
